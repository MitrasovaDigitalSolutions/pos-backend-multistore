<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Expense;
use App\Models\PricingCostComponentMapping;
use App\Models\Product;
use App\Models\ProductPriceLog;
use App\Models\ProductPriceRecommendation;
use App\Models\Production;
use App\Models\ProductionAdditionalCost;
use App\Support\StoreContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PriceRecommendationService
{
    public function resolveStoreUid(?string $explicitStoreUid = null): ?string
    {
        if ($explicitStoreUid !== null && $explicitStoreUid !== '') {
            return $explicitStoreUid;
        }

        if (StoreContext::enabled() && StoreContext::current()) {
            return StoreContext::current()->uid;
        }

        return null;
    }

    /**
     * Read fresh cached recommendation (< 24h) or calculate and store a new snapshot.
     */
    public function getOrCalculate(
        Product $product,
        ?string $storeUid,
        array $options = [],
        ?string $userUid = null
    ): array {
        $this->assertFinishedProduct($product);

        $defaults = $this->resolveSettingsDefaults();
        $lookbackDays = (int) ($options['lookback_days'] ?? $defaults['lookback_days']);
        $marginMode = (string) ($options['margin_mode'] ?? $defaults['margin_mode']);
        $roundingStep = (int) ($options['rounding_step'] ?? $defaults['rounding_step']);
        $minChangeThreshold = (int) ($options['min_change_threshold'] ?? $defaults['min_change_threshold']);
        $refresh = (bool) ($options['refresh'] ?? false);
        $hasCustomOverride = ($options['target_margin_percent'] ?? null) !== null
            || ! empty($options['as_of_date']);

        if (! $refresh && ! $hasCustomOverride) {
            $cached = $this->latestSnapshotQuery($storeUid, $product->uid)
                ->whereIn('status', [
                    ProductPriceRecommendation::STATUS_CALCULATED,
                    ProductPriceRecommendation::STATUS_APPLIED,
                ])
                ->where('expires_at', '>', now())
                ->where('lookback_days', $lookbackDays)
                ->where('margin_mode', $marginMode)
                ->where('rounding_step', $roundingStep)
                ->where('min_change_threshold', $minChangeThreshold)
                ->first();

            if ($cached) {
                return [
                    'recommendation' => $cached,
                    'cache_hit' => true,
                ];
            }
        }

        $fresh = $this->calculateAndStore($product, $storeUid, $options, $userUid);

        return [
            'recommendation' => $fresh,
            'cache_hit' => false,
        ];
    }

    /**
     * Compute 3-layer hybrid full-cost pricing recommendation and persist a 24h cached snapshot.
     */
    public function calculateAndStore(
        Product $product,
        ?string $storeUid,
        array $options = [],
        ?string $userUid = null
    ): ProductPriceRecommendation {
        $this->assertFinishedProduct($product);

        $defaults = $this->resolveSettingsDefaults();
        $lookbackDays = max(1, (int) ($options['lookback_days'] ?? $defaults['lookback_days']));
        $marginMode = (string) ($options['margin_mode'] ?? $defaults['margin_mode']);
        $roundingStep = max(1, (int) ($options['rounding_step'] ?? $defaults['rounding_step']));
        $minChangeThreshold = max(0, (int) ($options['min_change_threshold'] ?? $defaults['min_change_threshold']));

        $windowEndDate = ! empty($options['as_of_date'])
            ? Carbon::parse($options['as_of_date'])->startOfDay()
            : now()->startOfDay();
        $windowStartDate = $windowEndDate->copy()->subDays($lookbackDays - 1);
        $windowStart = $windowStartDate->toDateString();
        $windowEnd = $windowEndDate->toDateString();

        // Load active category mappings for the 3 hardcoded layers
        $mappingsQuery = PricingCostComponentMapping::withoutGlobalScope('store')
            ->with(['expenseCategory:uid,nama'])
            ->where('is_active', true);
        if ($storeUid !== null) {
            $mappingsQuery->where('store_uid', $storeUid);
        } else {
            $mappingsQuery->whereNull('store_uid');
        }
        $mappings = $mappingsQuery->get();

        $rawExtraCatUids = $mappings
            ->where('cost_component', PricingCostComponentMapping::COMPONENT_RAW_MATERIAL_HPP)
            ->pluck('expense_category_uid')
            ->all();
        $directBatchCatUids = $mappings
            ->where('cost_component', PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST)
            ->pluck('expense_category_uid')
            ->all();
        $overheadCatUids = $mappings
            ->where('cost_component', PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD)
            ->pluck('expense_category_uid')
            ->all();

        // Load completed non-void productions inside rolling window
        $productions = $this->queryCompletedProductions($storeUid, $windowStart, $windowEnd)
            ->with([
                'outputs:uid,production_uid,product_uid,kuantitas,hpp_satuan,subtotal_hpp',
                'additionalCosts.expenseCategory:uid,nama',
                'additionalCosts.expense:uid,status',
            ])
            ->get();

        $totalStoreQty = 0.0;
        $productProductionQty = 0.0;
        $allocatedDirectTotal = 0.0;
        $directCategoryTotals = [];
        $batchBreakdown = [];

        foreach ($productions as $prod) {
            $batchGoodQty = (float) $prod->outputs->sum('kuantitas');
            $productGoodInBatch = (float) $prod->outputs
                ->where('product_uid', $product->uid)
                ->sum('kuantitas');

            $totalStoreQty += $batchGoodQty;
            $productProductionQty += $productGoodInBatch;

            if ($batchGoodQty <= 0 || $productGoodInBatch <= 0) {
                continue;
            }

            $shareRatio = $productGoodInBatch / $batchGoodQty;
            $batchAllocated = 0.0;

            foreach ($prod->additionalCosts as $cost) {
                if (! in_array($cost->expense_category_uid, $directBatchCatUids, true)) {
                    continue;
                }
                if ($cost->expense && $cost->expense->status === 'void') {
                    continue;
                }

                $portion = ((float) $cost->nominal) * $shareRatio;
                $allocatedDirectTotal += $portion;
                $batchAllocated += $portion;

                $catUid = (string) $cost->expense_category_uid;
                if (! isset($directCategoryTotals[$catUid])) {
                    $directCategoryTotals[$catUid] = [
                        'expense_category_uid' => $catUid,
                        'nama' => $cost->expenseCategory?->nama ?? $cost->nama_biaya,
                        'allocated_total' => 0.0,
                    ];
                }
                $directCategoryTotals[$catUid]['allocated_total'] += $portion;
            }

            $batchBreakdown[] = [
                'production_uid' => $prod->uid,
                'nomor_produksi' => $prod->nomor_produksi,
                'product_good_qty' => $productGoodInBatch,
                'batch_good_qty' => $batchGoodQty,
                'allocated_direct_cost' => (int) round($batchAllocated),
            ];
        }

        // Layer 1: HPP Bahan Baku Murni from stockPriceRecord (+ optional non-stock supporting material category)
        $stockRec = $product->stockPriceRecord($storeUid);
        $baseRawHpp = (int) ($stockRec->harga_beli_avg ?: $stockRec->harga_beli ?: $product->harga_beli_avg ?: $product->harga_beli ?: 0);

        $rawExtraTotal = 0;
        $rawExtraBreakdown = [];
        if ($totalStoreQty > 0 && ! empty($rawExtraCatUids)) {
            $rawExpenses = $this->queryNonBatchActiveExpenses($storeUid, $rawExtraCatUids, $windowStart, $windowEnd)
                ->with(['category:uid,nama'])
                ->get();
            foreach ($rawExpenses as $exp) {
                $rawExtraTotal += (int) $exp->amount;
                $cid = (string) $exp->expense_category_uid;
                $rawExtraBreakdown[$cid]['expense_category_uid'] = $cid;
                $rawExtraBreakdown[$cid]['nama'] = $exp->category?->nama ?? $exp->nama;
                $rawExtraBreakdown[$cid]['amount_window'] = ($rawExtraBreakdown[$cid]['amount_window'] ?? 0) + (int) $exp->amount;
            }
        }
        $extraRawPerUnit = $totalStoreQty > 0 && $rawExtraTotal > 0
            ? (int) round($rawExtraTotal / $totalStoreQty)
            : 0;
        $rawMaterialHpp = $baseRawHpp + $extraRawPerUnit;

        // Layer 2: Biaya Langsung per Batch
        $directPerUnit = $productProductionQty > 0
            ? (int) round($allocatedDirectTotal / $productProductionQty)
            : 0;

        // Layer 3: Biaya Bulanan (Non-batch active expenses ÷ Total Qty Bagus Toko)
        $overheadTotal = 0;
        $overheadBreakdown = [];
        if (! empty($overheadCatUids)) {
            $overheadExpenses = $this->queryNonBatchActiveExpenses($storeUid, $overheadCatUids, $windowStart, $windowEnd)
                ->with(['category:uid,nama'])
                ->get();
            foreach ($overheadExpenses as $exp) {
                $overheadTotal += (int) $exp->amount;
                $cid = (string) $exp->expense_category_uid;
                $overheadBreakdown[$cid]['expense_category_uid'] = $cid;
                $overheadBreakdown[$cid]['nama'] = $exp->category?->nama ?? $exp->nama;
                $overheadBreakdown[$cid]['amount_window'] = ($overheadBreakdown[$cid]['amount_window'] ?? 0) + (int) $exp->amount;
            }
        }
        $overheadPerUnit = $totalStoreQty > 0
            ? (int) round($overheadTotal / $totalStoreQty)
            : 0;

        $fullCostPerUnit = $rawMaterialHpp + $directPerUnit + $overheadPerUnit;

        // Previous HPP & Full Cost comparison (prefer different window or changed cost, else latest snapshot / price log)
        [$prevRawHpp, $prevFullCost] = $this->resolvePreviousCosts(
            $product,
            $storeUid,
            $windowEnd,
            $rawMaterialHpp,
            $fullCostPerUnit
        );

        // Margins
        $currentSellingPrice = (int) ($stockRec->harga_jual ?: $product->harga_jual ?: 0);
        $storedMargin = (float) ($stockRec->margin ?: $product->margin ?: 0);
        $masterMarginPercent = $storedMargin > 0
            ? round($storedMargin, 2)
            : ($rawMaterialHpp > 0 && $currentSellingPrice > 0
                ? round((($currentSellingPrice - $rawMaterialHpp) / $rawMaterialHpp) * 100, 2)
                : 0.0);

        $actualNetMarginPercent = $fullCostPerUnit > 0
            ? round((($currentSellingPrice - $fullCostPerUnit) / $fullCostPerUnit) * 100, 2)
            : 0.0;

        if (isset($options['target_margin_percent']) && $options['target_margin_percent'] !== null && $options['target_margin_percent'] !== '') {
            $targetMarginPercent = round((float) $options['target_margin_percent'], 2);
        } elseif ($marginMode === ProductPriceRecommendation::MARGIN_MODE_APPLY_MASTER) {
            $targetMarginPercent = $masterMarginPercent;
        } else {
            $baselineSnapshot = $this->latestSnapshotQuery($storeUid, $product->uid)
                ->where('margin_mode', ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET)
                ->where('window_end', '<', $windowEnd)
                ->first()
                ?? $this->latestSnapshotQuery($storeUid, $product->uid)
                    ->where('margin_mode', ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET)
                    ->first();

            $targetMarginPercent = $baselineSnapshot
                ? (float) $baselineSnapshot->target_margin_percent
                : $actualNetMarginPercent;
        }

        // Warnings
        $warnings = [];
        if (empty($directBatchCatUids) && empty($overheadCatUids)) {
            $warnings[] = [
                'code' => 'no_pricing_expenses',
                'severity' => 'info',
                'message' => 'Belum ada kategori pengeluaran yang dipetakan pada menu Pemetaan Biaya Harga; hanya HPP Bahan Baku yang dihitung.',
            ];
        }
        if ($totalStoreQty <= 0) {
            $warnings[] = [
                'code' => 'insufficient_production_data',
                'severity' => 'warning',
                'message' => 'Belum ada output produksi bagus toko dalam rentang evaluasi. Biaya Bulanan = Rp 0 dan rekomendasi harga ditahan.',
            ];
        } elseif ($productProductionQty <= 0) {
            $warnings[] = [
                'code' => 'no_recent_product_batch',
                'severity' => 'info',
                'message' => 'Produk belum memiliki batch produksi selesai dalam rentang evaluasi; Biaya Langsung per Batch = Rp 0.',
            ];
        }

        // Abnormal overhead spike detection (30d > 2x 90d baseline)
        if ($lookbackDays <= 35 && $totalStoreQty > 0 && $overheadPerUnit > 0 && ! empty($overheadCatUids)) {
            $start90 = $windowEndDate->copy()->subDays(89)->toDateString();
            $prods90 = $this->queryCompletedProductions($storeUid, $start90, $windowEnd)
                ->with(['outputs:uid,production_uid,kuantitas'])
                ->get();
            $qty90 = (float) $prods90->sum(fn ($p) => (float) $p->outputs->sum('kuantitas'));
            $overheadTotal90 = (int) $this->queryNonBatchActiveExpenses($storeUid, $overheadCatUids, $start90, $windowEnd)->sum('amount');
            if ($qty90 > 0) {
                $overhead90PerUnit = round($overheadTotal90 / $qty90);
                if ($overhead90PerUnit > 0 && $overheadPerUnit > (2 * $overhead90PerUnit)) {
                    $warnings[] = [
                        'code' => 'abnormal_overhead_spike',
                        'severity' => 'warning',
                        'message' => 'Biaya Bulanan/pcs melonjak >2x lipat dibanding rata-rata 90 hari akibat volume produksi turun. Pertimbangkan evaluasi window 90 hari.',
                        'overhead_90d_per_unit' => (int) $overhead90PerUnit,
                    ];
                }
            }
        }

        // Calculate recommendation + symmetric rounding
        if ($totalStoreQty <= 0 && $currentSellingPrice > 0) {
            $rawRecommendedPrice = $currentSellingPrice;
            $recommendedSellingPrice = $currentSellingPrice;
            $priceDelta = 0;
            $priceDeltaPercent = 0.0;
            $action = ProductPriceRecommendation::ACTION_HOLD;
        } else {
            $rawRecommendedPrice = (int) round($fullCostPerUnit * (1 + ($targetMarginPercent / 100)));
            $recommendedSellingPrice = $roundingStep > 1
                ? (int) (round($rawRecommendedPrice / $roundingStep) * $roundingStep)
                : $rawRecommendedPrice;
            $priceDelta = $recommendedSellingPrice - $currentSellingPrice;
            $priceDeltaPercent = $currentSellingPrice > 0
                ? round(($priceDelta / $currentSellingPrice) * 100, 2)
                : 0.0;

            if ($marginMode === ProductPriceRecommendation::MARGIN_MODE_APPLY_MASTER
                && $currentSellingPrice > 0
                && $priceDeltaPercent > 25.0
            ) {
                $warnings[] = [
                    'code' => 'high_master_margin_warning',
                    'severity' => 'warning',
                    'message' => "Mode Margin Master menghasilkan lonjakan harga +{$priceDeltaPercent}% (>25%). Pertimbangkan beralih ke Mode 1 (Jaga Net Margin) atau ketik harga final manual.",
                ];
            }

            if (abs($priceDelta) < $minChangeThreshold) {
                $action = ProductPriceRecommendation::ACTION_STABLE;
                if ($priceDelta !== 0) {
                    $warnings[] = [
                        'code' => 'within_stability_threshold',
                        'severity' => 'info',
                        'message' => 'Selisih perubahan harga masih di bawah Threshold Stabil Rp ' . number_format($minChangeThreshold, 0, ',', '.'),
                    ];
                }
            } else {
                $action = $priceDelta > 0
                    ? ProductPriceRecommendation::ACTION_INCREASE
                    : ProductPriceRecommendation::ACTION_DECREASE;
            }
        }

        $now = now();
        $breakdown = [
            'raw_material_hpp_base' => $baseRawHpp,
            'raw_material_extra_per_unit' => $extraRawPerUnit,
            'raw_material_extra_categories' => array_values($rawExtraBreakdown),
            'direct_batch_total_allocated' => (int) round($allocatedDirectTotal),
            'direct_batch_categories' => array_map(fn ($r) => [
                'expense_category_uid' => $r['expense_category_uid'],
                'nama' => $r['nama'],
                'allocated_total' => (int) round($r['allocated_total']),
                'per_unit' => $productProductionQty > 0 ? (int) round($r['allocated_total'] / $productProductionQty) : 0,
            ], array_values($directCategoryTotals)),
            'direct_batches' => $batchBreakdown,
            'monthly_overhead_total' => $overheadTotal,
            'monthly_overhead_categories' => array_values($overheadBreakdown),
            'presets' => [
                'exact' => $rawRecommendedPrice,
                'round_500' => (int) (round($rawRecommendedPrice / 500) * 500),
                'round_1000' => (int) (round($rawRecommendedPrice / 1000) * 1000),
            ],
            'deltas_vs_previous' => [
                'raw_material_hpp_delta' => $prevRawHpp !== null ? $rawMaterialHpp - $prevRawHpp : null,
                'full_cost_delta' => $prevFullCost !== null ? $fullCostPerUnit - $prevFullCost : null,
            ],
        ];

        return DB::transaction(function () use (
            $storeUid,
            $product,
            $lookbackDays,
            $windowStart,
            $windowEnd,
            $marginMode,
            $totalStoreQty,
            $productProductionQty,
            $rawMaterialHpp,
            $directPerUnit,
            $overheadPerUnit,
            $fullCostPerUnit,
            $prevRawHpp,
            $prevFullCost,
            $currentSellingPrice,
            $masterMarginPercent,
            $actualNetMarginPercent,
            $targetMarginPercent,
            $roundingStep,
            $minChangeThreshold,
            $rawRecommendedPrice,
            $recommendedSellingPrice,
            $priceDelta,
            $priceDeltaPercent,
            $action,
            $warnings,
            $breakdown,
            $userUid,
            $now
        ) {
            $supersedeQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                ->where('product_uid', $product->uid)
                ->where('status', ProductPriceRecommendation::STATUS_CALCULATED);
            if ($storeUid !== null) {
                $supersedeQuery->where('store_uid', $storeUid);
            } else {
                $supersedeQuery->whereNull('store_uid');
            }
            $supersedeQuery->update(['status' => ProductPriceRecommendation::STATUS_SUPERSEDED]);

            $recModel = new ProductPriceRecommendation([
                'store_uid' => $storeUid,
                'product_uid' => $product->uid,
                'lookback_days' => $lookbackDays,
                'window_start' => $windowStart,
                'window_end' => $windowEnd,
                'margin_mode' => $marginMode,
                'total_store_production_qty' => round($totalStoreQty, 3),
                'product_production_qty' => round($productProductionQty, 3),
                'raw_material_hpp' => $rawMaterialHpp,
                'direct_production_cost_per_unit' => $directPerUnit,
                'general_overhead_per_unit' => $overheadPerUnit,
                'full_cost_per_unit' => $fullCostPerUnit,
                'previous_raw_material_hpp' => $prevRawHpp,
                'previous_full_cost_per_unit' => $prevFullCost,
                'current_selling_price' => $currentSellingPrice,
                'master_margin_percent' => $masterMarginPercent,
                'actual_net_margin_percent' => $actualNetMarginPercent,
                'target_margin_percent' => $targetMarginPercent,
                'rounding_step' => $roundingStep,
                'min_change_threshold' => $minChangeThreshold,
                'raw_recommended_price' => $rawRecommendedPrice,
                'recommended_selling_price' => $recommendedSellingPrice,
                'applied_selling_price' => null,
                'price_delta' => $priceDelta,
                'price_delta_percent' => $priceDeltaPercent,
                'action_suggestion' => $action,
                'status' => ProductPriceRecommendation::STATUS_CALCULATED,
                'warnings_json' => $warnings,
                'breakdown_json' => $breakdown,
                'calculated_by_uid' => $userUid,
                'calculated_at' => $now,
                'expires_at' => $now->copy()->addHours(24),
            ]);
            // Use saveQuietly so single-store mode keeps explicit store_uid = null safely
            $recModel->saveQuietly();

            return $recModel->fresh();
        });
    }

    /**
     * Apply final office decision price to Product/ProductStore and log price change.
     */
    public function apply(Product $product, ?string $storeUid, array $payload, ?string $userUid): array
    {
        $this->assertFinishedProduct($product);

        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE, false),
            403,
            'Perubahan harga produk di toko cabang tidak diizinkan.'
        );

        $snapshot = null;
        if (! empty($payload['recommendation_uid'])) {
            $snapQuery = $this->latestSnapshotQuery($storeUid, $product->uid)
                ->where('uid', $payload['recommendation_uid']);
            $snapshot = $snapQuery->firstOrFail();
        } else {
            $snapshot = $this->latestSnapshotQuery($storeUid, $product->uid)->first()
                ?? $this->calculateAndStore($product, $storeUid, [], $userUid);
        }

        $finalPrice = array_key_exists('final_selling_price', $payload) && $payload['final_selling_price'] !== null
            ? (int) $payload['final_selling_price']
            : (int) $snapshot->recommended_selling_price;

        if ($finalPrice <= 0) {
            throw ValidationException::withMessages([
                'final_selling_price' => ['Harga jual final harus lebih dari 0.'],
            ]);
        }

        $now = now();

        DB::transaction(function () use ($product, $storeUid, $snapshot, $finalPrice, $payload, $userUid, $now) {
            $rec = $product->stockPriceRecord($storeUid);
            $hargaLama = (int) ($rec->harga_jual ?? 0);
            $hpp = (int) ($rec->harga_beli ?? 0);
            $marginBaru = $hpp > 0 ? round((($finalPrice - $hpp) / $hpp) * 100, 2) : 0.00;

            $rec->harga_jual = $finalPrice;
            $rec->margin = $marginBaru;
            $rec->price_log_sumber = 'price_recommendation';
            $rec->price_log_referensi_uid = $snapshot->uid;
            $rec->price_log_catatan = $payload['catatan']
                ?? 'Penerapan harga jual final (' . number_format($hargaLama, 0, ',', '.') . ' -> ' . number_format($finalPrice, 0, ',', '.') . ')';
            $rec->save();

            // Supersede any other open calculated rows when applying
            $supQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                ->where('product_uid', $product->uid)
                ->where('uid', '!=', $snapshot->uid)
                ->where('status', ProductPriceRecommendation::STATUS_CALCULATED);
            if ($storeUid !== null) {
                $supQuery->where('store_uid', $storeUid);
            } else {
                $supQuery->whereNull('store_uid');
            }
            $supQuery->update(['status' => ProductPriceRecommendation::STATUS_SUPERSEDED]);

            $snapshot->update([
                'status' => ProductPriceRecommendation::STATUS_APPLIED,
                'applied_selling_price' => $finalPrice,
                'applied_by_uid' => $userUid,
                'applied_at' => $now,
            ]);

            ActivityLog::log(
                'apply_price_recommendation',
                "Menerapkan harga jual '{$product->nama}' ke Rp " . number_format($finalPrice, 0, ',', '.'),
                $product,
                [
                    'recommendation_uid' => $snapshot->uid,
                    'old_price' => $hargaLama,
                    'recommended_price' => (int) $snapshot->recommended_selling_price,
                    'final_price' => $finalPrice,
                ]
            );
        });

        return [
            'recommendation' => $snapshot->fresh(),
            'product_uid' => $product->uid,
            'store_uid' => $storeUid,
            'applied_selling_price' => $finalPrice,
        ];
    }

    /**
     * Radar overview & product list for all finished goods in the store.
     */
    public function listRadar(?string $storeUid, array $filters = []): array
    {
        $productsQuery = Product::query()
            ->where('is_raw_material', false)
            ->where('is_jasa', false)
            ->where('status', 'active')
            ->with(['category:uid,nama']);

        if (StoreContext::enabled() && $storeUid !== null) {
            $productsQuery->whereHas('productStores', fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid))
                ->with(['productStores' => fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid)]);
        }

        if (! empty($filters['search'])) {
            $kw = (string) $filters['search'];
            $productsQuery->where(fn ($q) => $q->where('nama', 'ilike', "%{$kw}%")->orWhere('barcode', 'ilike', "%{$kw}%"));
        }

        $products = $productsQuery->orderBy('nama')->get();

        $snapsQuery = ProductPriceRecommendation::withoutGlobalScope('store')
            ->whereIn('product_uid', $products->pluck('uid'))
            ->whereIn('status', [
                ProductPriceRecommendation::STATUS_CALCULATED,
                ProductPriceRecommendation::STATUS_APPLIED,
            ])
            ->orderByDesc('calculated_at');
        if ($storeUid !== null) {
            $snapsQuery->where('store_uid', $storeUid);
        } else {
            $snapsQuery->whereNull('store_uid');
        }
        $latestByProduct = $snapsQuery->get()->unique('product_uid')->keyBy('product_uid');

        $counts = [
            'total_products' => $products->count(),
            'increase' => 0,
            'decrease' => 0,
            'stable' => 0,
            'hold' => 0,
            'uncached' => 0,
            'fresh' => 0,
        ];

        $actionFilter = $filters['action'] ?? null;
        $rows = [];

        foreach ($products as $product) {
            $snap = $latestByProduct->get($product->uid);
            $storeRec = (StoreContext::enabled() && $storeUid !== null)
                ? $product->productStores->firstWhere('store_uid', $storeUid)
                : $product;

            $isFresh = $snap && $snap->isFresh();
            if ($snap && $isFresh) {
                $counts['fresh']++;
            }

            if (! $snap) {
                $counts['uncached']++;
                $rowAction = 'uncached';
            } else {
                $act = $snap->action_suggestion;
                if (isset($counts[$act])) {
                    $counts[$act]++;
                }
                $rowAction = $act;
            }

            if ($actionFilter && $actionFilter !== 'all' && $rowAction !== $actionFilter) {
                continue;
            }

            $rows[] = [
                'product_uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'category_nama' => $product->category?->nama,
                'current_selling_price' => (int) ($storeRec?->harga_jual ?? $product->harga_jual ?? 0),
                'raw_material_hpp_current' => (int) ($snap?->raw_material_hpp ?? ($storeRec?->harga_beli_avg ?: $storeRec?->harga_beli ?: 0)),
                'previous_raw_material_hpp' => $snap?->previous_raw_material_hpp,
                'previous_full_cost_per_unit' => $snap?->previous_full_cost_per_unit,
                'direct_production_cost_per_unit' => $snap?->direct_production_cost_per_unit ?? 0,
                'general_overhead_per_unit' => $snap?->general_overhead_per_unit ?? 0,
                'full_cost_per_unit' => $snap?->full_cost_per_unit,
                'actual_net_margin_percent' => $snap?->actual_net_margin_percent,
                'target_margin_percent' => $snap?->target_margin_percent,
                'recommended_selling_price' => $snap?->recommended_selling_price,
                'applied_selling_price' => $snap?->applied_selling_price,
                'price_delta' => $snap?->price_delta,
                'action_suggestion' => $rowAction,
                'status' => $snap?->status ?? 'uncached',
                'is_fresh' => (bool) $isFresh,
                'calculated_at' => $snap?->calculated_at?->toIso8601String(),
                'warnings' => $snap?->warnings_json ?? [],
            ];
        }

        $defaults = $this->resolveSettingsDefaults();

        return [
            'settings' => $defaults,
            'summary' => $counts,
            'items' => $rows,
        ];
    }

    /**
     * Bulk recalculate price recommendations for active finished goods (or selected product_uids).
     */
    public function calculateBulk(?string $storeUid, array $options = [], ?string $userUid = null): array
    {
        $productsQuery = Product::query()
            ->where('is_raw_material', false)
            ->where('is_jasa', false)
            ->where('status', 'active');

        if (! empty($options['product_uids'])) {
            $productsQuery->whereIn('uid', $options['product_uids']);
        }
        if (StoreContext::enabled() && $storeUid !== null) {
            $productsQuery->whereHas('productStores', fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid));
        }

        $products = $productsQuery->orderBy('nama')->get();
        $calculated = [];
        foreach ($products as $product) {
            $calculated[] = $this->calculateAndStore($product, $storeUid, $options, $userUid);
        }

        return [
            'recalculated_count' => count($calculated),
            'items' => $calculated,
        ];
    }

    public function history(Product $product, ?string $storeUid, int $perPage = 15): LengthAwarePaginator
    {
        $this->assertFinishedProduct($product);

        return $this->latestSnapshotQuery($storeUid, $product->uid)
            ->with(['calculatedBy:uid,name', 'appliedBy:uid,name'])
            ->paginate($perPage);
    }

    private function assertFinishedProduct(Product $product): void
    {
        if ($product->is_raw_material) {
            throw ValidationException::withMessages([
                'product_uid' => ['Rekomendasi harga jual hanya berlaku untuk barang jadi, bukan bahan baku.'],
            ]);
        }
    }

    private function resolveSettingsDefaults(): array
    {
        $marginMode = (string) AppSetting::getValue(
            AppSetting::PRICING_DEFAULT_MARGIN_MODE,
            ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET
        );
        if (! in_array($marginMode, ProductPriceRecommendation::validMarginModes(), true)) {
            $marginMode = ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET;
        }

        return [
            'margin_mode' => $marginMode,
            'min_change_threshold' => max(0, (int) AppSetting::getValue(AppSetting::PRICING_MIN_CHANGE_THRESHOLD, 1000)),
            'rounding_step' => max(1, (int) AppSetting::getValue(AppSetting::PRICING_DEFAULT_ROUNDING_STEP, 500)),
            'lookback_days' => max(1, (int) AppSetting::getValue(AppSetting::PRICING_LOOKBACK_DAYS, 30)),
        ];
    }

    private function queryCompletedProductions(?string $storeUid, string $startDate, string $endDate)
    {
        $query = Production::withoutGlobalScope('store')
            ->where('status', 'completed')
            ->whereNull('voided_at')
            ->whereRaw('COALESCE(tanggal_selesai, tanggal, tanggal_mulai) BETWEEN ? AND ?', [$startDate, $endDate]);

        if (StoreContext::enabled() && $storeUid !== null) {
            $query->where('store_uid', $storeUid);
        }

        return $query;
    }

    private function queryNonBatchActiveExpenses(?string $storeUid, array $categoryUids, string $startDate, string $endDate)
    {
        $query = Expense::withoutGlobalScope('store')
            ->whereIn('expense_category_uid', $categoryUids)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'void');
            })
            ->whereDate('tanggal', '>=', $startDate)
            ->whereDate('tanggal', '<=', $endDate)
            ->whereNotIn('uid', function ($sub) {
                $sub->select('expense_uid')
                    ->from('production_additional_costs')
                    ->whereNotNull('expense_uid');
            });

        if (StoreContext::enabled() && $storeUid !== null) {
            $query->where('store_uid', $storeUid);
        }

        return $query;
    }

    private function latestSnapshotQuery(?string $storeUid, string $productUid)
    {
        $query = ProductPriceRecommendation::withoutGlobalScope('store')
            ->where('product_uid', $productUid)
            ->orderByDesc('calculated_at')
            ->orderByDesc('created_at');

        if ($storeUid !== null) {
            $query->where('store_uid', $storeUid);
        } else {
            $query->whereNull('store_uid');
        }

        return $query;
    }

    private function resolvePreviousCosts(
        Product $product,
        ?string $storeUid,
        string $windowEnd,
        int $currentRawHpp,
        int $currentFullCost
    ): array {
        $prevSnap = $this->latestSnapshotQuery($storeUid, $product->uid)
            ->where(function ($q) use ($windowEnd, $currentRawHpp, $currentFullCost) {
                $q->where('window_end', '<', $windowEnd)
                    ->orWhere('raw_material_hpp', '!=', $currentRawHpp)
                    ->orWhere('full_cost_per_unit', '!=', $currentFullCost);
            })
            ->first()
            ?? $this->latestSnapshotQuery($storeUid, $product->uid)->first();

        if ($prevSnap) {
            return [
                $prevSnap->raw_material_hpp !== null ? (int) $prevSnap->raw_material_hpp : null,
                $prevSnap->full_cost_per_unit !== null ? (int) $prevSnap->full_cost_per_unit : null,
            ];
        }

        $logQuery = ProductPriceLog::query()
            ->where('product_uid', $product->uid)
            ->orderByDesc('created_at');
        if ($storeUid !== null) {
            $logQuery->where('store_uid', $storeUid);
        }
        $latestLog = $logQuery->first();

        if ($latestLog) {
            $prevRaw = $latestLog->harga_beli_avg_lama ?? $latestLog->harga_beli_lama;
            return [$prevRaw !== null ? (int) $prevRaw : null, null];
        }

        return [null, null];
    }
}
