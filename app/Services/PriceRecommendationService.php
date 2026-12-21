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
use App\Support\StoreContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

        $hasExplicitLookback = isset($options['lookback_days']) && $options['lookback_days'] !== null && $options['lookback_days'] !== '';
        $hasExplicitMarginMode = isset($options['margin_mode']) && $options['margin_mode'] !== null && $options['margin_mode'] !== '';
        $hasExplicitRounding = isset($options['rounding_step']) && $options['rounding_step'] !== null && $options['rounding_step'] !== '';
        $hasExplicitThreshold = isset($options['min_change_threshold']) && $options['min_change_threshold'] !== null && $options['min_change_threshold'] !== '';

        $refresh = (bool) ($options['refresh'] ?? false);
        $hasCustomOverride = ($options['target_margin_percent'] ?? null) !== null
            || ! empty($options['as_of_date']);

        if (! $refresh && ! $hasCustomOverride) {
            $cacheQuery = $this->latestSnapshotQuery($storeUid, $product->uid)
                ->whereIn('status', [
                    ProductPriceRecommendation::STATUS_CALCULATED,
                    ProductPriceRecommendation::STATUS_APPLIED,
                ])
                ->where('expires_at', '>', now());

            if ($hasExplicitLookback) {
                $cacheQuery->where('lookback_days', (int) $options['lookback_days']);
            }
            if ($hasExplicitMarginMode) {
                $cacheQuery->where('margin_mode', (string) $options['margin_mode']);
            }
            if ($hasExplicitRounding) {
                $cacheQuery->where('rounding_step', (int) $options['rounding_step']);
            }
            if ($hasExplicitThreshold) {
                $cacheQuery->where('min_change_threshold', (int) $options['min_change_threshold']);
            }

            $cached = $cacheQuery->first();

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

        $ctx = $this->buildStoreWindowContext($storeUid, $options);
        $prefetchedSnaps = $this->latestSnapshotQuery($storeUid, $product->uid)
            ->orderByDesc('uid')
            ->get();

        $prefetchedLog = null;
        if ($prefetchedSnaps->isEmpty()) {
            $logQuery = ProductPriceLog::query()
                ->where('product_uid', $product->uid)
                ->orderByDesc('created_at');
            if ($storeUid !== null) {
                $logQuery->where('store_uid', $storeUid);
            }
            $prefetchedLog = $logQuery->first();
        }

        $now = now();
        $payload = $this->computeSnapshotPayload($product, $storeUid, $ctx, $prefetchedSnaps, $prefetchedLog, $userUid, $now);

        return DB::transaction(function () use ($storeUid, $product, $payload) {
            $supersedeQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                ->where('product_uid', $product->uid)
                ->where('status', ProductPriceRecommendation::STATUS_CALCULATED);
            if ($storeUid !== null) {
                $supersedeQuery->where('store_uid', $storeUid);
            } else {
                $supersedeQuery->whereNull('store_uid');
            }
            $supersedeQuery->update(['status' => ProductPriceRecommendation::STATUS_SUPERSEDED]);

            $recModel = new ProductPriceRecommendation($payload);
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
     * Dedicated Radar KPI summary, active settings, and mapped expense totals without pagination or heavy board payloads.
     */
    public function getRadarSummary(?string $storeUid, array $options = []): array
    {
        $defaults = $this->resolveSettingsDefaults();
        $lookbackDays = max(7, min(365, (int) ($options['lookback_days'] ?? $defaults['lookback_days'])));
        $asOfDate = ! empty($options['as_of_date']) ? (string) $options['as_of_date'] : null;

        $nowStr = now()->format('Y-m-d H:i:s');
        $agg = $this->activeFinishedProductsBaseQuery($storeUid)
            ->leftJoinSub($this->latestSnapshotsSubquery($storeUid), 'latest_snap', 'latest_snap.product_uid', '=', 'products.uid')
            ->selectRaw(
                'COUNT(*) as total_products, '
                . "SUM(CASE WHEN latest_snap.uid IS NOT NULL AND latest_snap.action_suggestion = 'increase' THEN 1 ELSE 0 END) as increase_count, "
                . "SUM(CASE WHEN latest_snap.uid IS NOT NULL AND latest_snap.action_suggestion = 'decrease' THEN 1 ELSE 0 END) as decrease_count, "
                . "SUM(CASE WHEN latest_snap.uid IS NOT NULL AND latest_snap.action_suggestion = 'stable' THEN 1 ELSE 0 END) as stable_count, "
                . "SUM(CASE WHEN latest_snap.uid IS NOT NULL AND latest_snap.action_suggestion = 'hold' THEN 1 ELSE 0 END) as hold_count, "
                . 'SUM(CASE WHEN latest_snap.uid IS NULL THEN 1 ELSE 0 END) as uncached_count, '
                . 'SUM(CASE WHEN latest_snap.uid IS NOT NULL AND latest_snap.expires_at > ? THEN 1 ELSE 0 END) as fresh_count',
                [$nowStr]
            )
            ->toBase()
            ->first();

        return [
            'settings' => $defaults,
            'summary' => [
                'total_products' => (int) ($agg->total_products ?? 0),
                'increase' => (int) ($agg->increase_count ?? 0),
                'decrease' => (int) ($agg->decrease_count ?? 0),
                'stable' => (int) ($agg->stable_count ?? 0),
                'hold' => (int) ($agg->hold_count ?? 0),
                'uncached' => (int) ($agg->uncached_count ?? 0),
                'fresh' => (int) ($agg->fresh_count ?? 0),
            ],
            'mapped_costs' => $this->computeMappedCostsSummary($storeUid, $lookbackDays, $asOfDate),
        ];
    }

    /**
     * SQL-paginated Radar product list filtered by action, search keyword, and category.
     */
    public function listRadarPaginated(
        ?string $storeUid,
        array $filters = [],
        int $perPage = 15,
        int $page = 1
    ): LengthAwarePaginator {
        $with = ['category:uid,nama'];
        if (StoreContext::enabled() && $storeUid !== null) {
            $with['productStores'] = fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid);
        }

        $query = $this->activeFinishedProductsBaseQuery($storeUid)
            ->with($with)
            ->leftJoinSub($this->latestSnapshotsSubquery($storeUid), 'latest_snap', 'latest_snap.product_uid', '=', 'products.uid');

        if (! empty($filters['category_uid'])) {
            $query->where('products.category_uid', (string) $filters['category_uid']);
        }

        if (! empty($filters['search'])) {
            $kw = (string) $filters['search'];
            $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(fn ($q) => $q->where('products.nama', $likeOp, "%{$kw}%")->orWhere('products.barcode', $likeOp, "%{$kw}%"));
        }

        $actionFilter = $filters['action'] ?? null;
        if ($actionFilter && $actionFilter !== 'all') {
            if ($actionFilter === 'uncached') {
                $query->whereNull('latest_snap.uid');
            } else {
                $query->where('latest_snap.action_suggestion', $actionFilter);
            }
        }

        $paginator = $query
            ->orderBy('products.nama')
            ->orderBy('products.uid')
            ->paginate($perPage, ['products.*', 'latest_snap.uid as latest_snap_uid'], 'page', $page);

        $snapUids = collect($paginator->items())
            ->pluck('latest_snap_uid')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $snapsByUid = ! empty($snapUids)
            ? ProductPriceRecommendation::withoutGlobalScope('store')
                ->whereIn('uid', $snapUids)
                ->get()
                ->keyBy('uid')
            : collect();

        $mapped = $paginator->getCollection()->map(function (Product $product) use ($storeUid, $snapsByUid) {
            $snap = $product->latest_snap_uid ? $snapsByUid->get($product->latest_snap_uid) : null;
            $storeRec = (StoreContext::enabled() && $storeUid !== null)
                ? $product->productStores->firstWhere('store_uid', $storeUid)
                : $product;

            $isFresh = $snap && $snap->isFresh();
            $rowAction = $snap ? $snap->action_suggestion : 'uncached';

            return [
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
        });

        $paginator->setCollection($mapped);

        return $paginator;
    }

    /**
     * Chunk-safe bulk recalculation (capped at 500 SKUs per call) using shared store-window pre-aggregation.
     */
    public function calculateBulk(?string $storeUid, array $options = [], ?string $userUid = null): array
    {
        $now = now();
        $nowStr = $now->format('Y-m-d H:i:s');
        $limit = min(500, max(1, (int) ($options['limit'] ?? 500)));
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $onlyStale = filter_var($options['only_stale'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $saveAsDefault = array_key_exists('save_as_default', $options) && $options['save_as_default'] !== null
            ? filter_var($options['save_as_default'], FILTER_VALIDATE_BOOLEAN)
            : empty($options['product_uids']);

        if ($saveAsDefault) {
            $this->persistPricingDefaultSettings($options);
        }

        $baseQuery = $this->activeFinishedProductsBaseQuery($storeUid);
        if (! empty($options['product_uids'])) {
            $baseQuery->whereIn('products.uid', $options['product_uids']);
        }
        if ($onlyStale) {
            $baseQuery->leftJoinSub($this->latestSnapshotsSubquery($storeUid), 'latest_snap', 'latest_snap.product_uid', '=', 'products.uid')
                ->where(function ($q) use ($nowStr) {
                    $q->whereNull('latest_snap.uid')
                        ->orWhere('latest_snap.expires_at', '<=', $nowStr);
                });
        }

        $totalProducts = (clone $baseQuery)->count();

        $fetchQuery = (clone $baseQuery)->select('products.*');
        if (StoreContext::enabled() && $storeUid !== null) {
            $fetchQuery->with(['productStores' => fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid)]);
        }

        $targetProducts = $fetchQuery
            ->orderBy('products.nama')
            ->orderBy('products.uid')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $actionSummary = [
            ProductPriceRecommendation::ACTION_INCREASE => 0,
            ProductPriceRecommendation::ACTION_DECREASE => 0,
            ProductPriceRecommendation::ACTION_STABLE => 0,
            ProductPriceRecommendation::ACTION_HOLD => 0,
        ];
        $recalculatedCount = $targetProducts->count();

        if ($recalculatedCount > 0) {
            $ctx = $this->buildStoreWindowContext($storeUid, $options);

            foreach ($targetProducts->chunk(100) as $chunk) {
                $chunkUids = $chunk->pluck('uid')->values()->all();

                $snapsQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                    ->whereIn('product_uid', $chunkUids)
                    ->orderByDesc('calculated_at')
                    ->orderByDesc('created_at')
                    ->orderByDesc('uid');
                if ($storeUid !== null) {
                    $snapsQuery->where('store_uid', $storeUid);
                } else {
                    $snapsQuery->whereNull('store_uid');
                }
                $snapsByProduct = $snapsQuery->get([
                    'uid',
                    'product_uid',
                    'store_uid',
                    'margin_mode',
                    'window_end',
                    'raw_material_hpp',
                    'full_cost_per_unit',
                    'target_margin_percent',
                    'calculated_at',
                    'created_at',
                ])->groupBy('product_uid');

                $missingLogUids = array_values(array_diff($chunkUids, $snapsByProduct->keys()->all()));
                $logsByProduct = collect();
                if (! empty($missingLogUids)) {
                    $logQuery = ProductPriceLog::query()
                        ->whereIn('product_uid', $missingLogUids)
                        ->orderByDesc('created_at');
                    if ($storeUid !== null) {
                        $logQuery->where('store_uid', $storeUid);
                    }
                    $logsByProduct = $logQuery->get()->unique('product_uid')->keyBy('product_uid');
                }

                $insertRows = [];
                foreach ($chunk as $product) {
                    $payload = $this->computeSnapshotPayload(
                        $product,
                        $storeUid,
                        $ctx,
                        $snapsByProduct->get($product->uid, collect()),
                        $logsByProduct->get($product->uid),
                        $userUid,
                        $now
                    );

                    $action = $payload['action_suggestion'];
                    if (isset($actionSummary[$action])) {
                        $actionSummary[$action]++;
                    }

                    $insertRows[] = [
                        'uid' => (string) Str::uuid(),
                        'store_uid' => $payload['store_uid'],
                        'product_uid' => $payload['product_uid'],
                        'lookback_days' => $payload['lookback_days'],
                        'window_start' => $payload['window_start'],
                        'window_end' => $payload['window_end'],
                        'margin_mode' => $payload['margin_mode'],
                        'total_store_production_qty' => $payload['total_store_production_qty'],
                        'product_production_qty' => $payload['product_production_qty'],
                        'raw_material_hpp' => $payload['raw_material_hpp'],
                        'direct_production_cost_per_unit' => $payload['direct_production_cost_per_unit'],
                        'general_overhead_per_unit' => $payload['general_overhead_per_unit'],
                        'full_cost_per_unit' => $payload['full_cost_per_unit'],
                        'previous_raw_material_hpp' => $payload['previous_raw_material_hpp'],
                        'previous_full_cost_per_unit' => $payload['previous_full_cost_per_unit'],
                        'current_selling_price' => $payload['current_selling_price'],
                        'master_margin_percent' => $payload['master_margin_percent'],
                        'actual_net_margin_percent' => $payload['actual_net_margin_percent'],
                        'target_margin_percent' => $payload['target_margin_percent'],
                        'rounding_step' => $payload['rounding_step'],
                        'min_change_threshold' => $payload['min_change_threshold'],
                        'raw_recommended_price' => $payload['raw_recommended_price'],
                        'recommended_selling_price' => $payload['recommended_selling_price'],
                        'applied_selling_price' => null,
                        'price_delta' => $payload['price_delta'],
                        'price_delta_percent' => $payload['price_delta_percent'],
                        'action_suggestion' => $action,
                        'status' => $payload['status'],
                        'warnings_json' => json_encode($payload['warnings_json']),
                        'breakdown_json' => json_encode($payload['breakdown_json']),
                        'calculated_by_uid' => $payload['calculated_by_uid'],
                        'applied_by_uid' => null,
                        'calculated_at' => $nowStr,
                        'expires_at' => $payload['expires_at']->format('Y-m-d H:i:s'),
                        'applied_at' => null,
                        'created_at' => $nowStr,
                        'updated_at' => $nowStr,
                    ];
                }

                DB::transaction(function () use ($storeUid, $chunkUids, $insertRows) {
                    $supersedeQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                        ->whereIn('product_uid', $chunkUids)
                        ->where('status', ProductPriceRecommendation::STATUS_CALCULATED);
                    if ($storeUid !== null) {
                        $supersedeQuery->where('store_uid', $storeUid);
                    } else {
                        $supersedeQuery->whereNull('store_uid');
                    }
                    $supersedeQuery->update(['status' => ProductPriceRecommendation::STATUS_SUPERSEDED]);

                    DB::table('product_price_recommendations')->insert($insertRows);
                });
            }
        }

        if ($onlyStale) {
            $remaining = max(0, $totalProducts - $recalculatedCount);
            $hasMore = $remaining > 0 && $recalculatedCount > 0;
            $nextOffset = $hasMore ? 0 : null;
        } else {
            $next = $offset + $recalculatedCount;
            $hasMore = $next < $totalProducts && $recalculatedCount > 0;
            $nextOffset = $hasMore ? $next : null;
        }

        return [
            'settings' => $this->resolveSettingsDefaults(),
            'recalculated_count' => $recalculatedCount,
            'total_products' => $totalProducts,
            'processed_offset' => $offset,
            'limit' => $limit,
            'next_offset' => $nextOffset,
            'has_more' => $hasMore,
            'summary' => $actionSummary,
        ];
    }

    public function history(Product $product, ?string $storeUid, int $perPage = 15): LengthAwarePaginator
    {
        $this->assertFinishedProduct($product);

        return $this->latestSnapshotQuery($storeUid, $product->uid)
            ->with(['calculatedBy:uid,name', 'appliedBy:uid,name'])
            ->paginate($perPage);
    }

    /**
     * Base query for active finished-goods SKUs scoped to the store when multi-store is enabled.
     */
    private function activeFinishedProductsBaseQuery(?string $storeUid)
    {
        $query = Product::query()
            ->where('products.is_raw_material', false)
            ->where('products.is_jasa', false)
            ->where('products.status', 'active');

        if (StoreContext::enabled() && $storeUid !== null) {
            $query->whereHas('productStores', fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $storeUid));
        }

        return $query;
    }

    /**
     * Subquery returning the latest calculated/applied snapshot UID and key status fields per product_uid.
     */
    private function latestSnapshotsSubquery(?string $storeUid)
    {
        $ranked = DB::table('product_price_recommendations')
            ->select([
                'uid',
                'product_uid',
                'action_suggestion',
                'status',
                'expires_at',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY product_uid ORDER BY calculated_at DESC, created_at DESC, uid DESC) as rn'),
            ])
            ->whereIn('status', [
                ProductPriceRecommendation::STATUS_CALCULATED,
                ProductPriceRecommendation::STATUS_APPLIED,
            ]);

        if ($storeUid !== null) {
            $ranked->where('store_uid', $storeUid);
        } else {
            $ranked->whereNull('store_uid');
        }

        return DB::query()
            ->fromSub($ranked, 'ranked_snaps')
            ->select(['uid', 'product_uid', 'action_suggestion', 'status', 'expires_at'])
            ->where('rn', 1);
    }

    /**
     * Sum mapped non-void expenses inside the lookback window grouped by cost layer.
     */
    private function computeMappedCostsSummary(?string $storeUid, int $lookbackDays, ?string $asOfDate): array
    {
        $windowEndDate = $asOfDate ? Carbon::parse($asOfDate)->startOfDay() : now()->startOfDay();
        $windowStart = $windowEndDate->copy()->subDays(max(1, $lookbackDays) - 1)->toDateString();
        $windowEnd = $windowEndDate->toDateString();

        $query = DB::table('pricing_cost_component_mappings as m')
            ->join('expense_categories as ec', 'ec.uid', '=', 'm.expense_category_uid')
            ->join('expenses as e', 'e.expense_category_uid', '=', 'ec.uid')
            ->where('m.is_active', true)
            ->where(function ($q) {
                $q->whereNull('e.status')->orWhere('e.status', '!=', 'void');
            })
            ->whereDate('e.tanggal', '>=', $windowStart)
            ->whereDate('e.tanggal', '<=', $windowEnd);

        if ($storeUid !== null) {
            $query->where('m.store_uid', $storeUid);
        } else {
            $query->whereNull('m.store_uid');
        }

        if (StoreContext::enabled() && $storeUid !== null) {
            $query->where('ec.store_uid', $storeUid)
                ->where('e.store_uid', $storeUid);
        }

        $byComponent = $query
            ->select('m.cost_component', DB::raw('SUM(e.amount) as total_amount'))
            ->groupBy('m.cost_component')
            ->pluck('total_amount', 'm.cost_component');

        $directBatchTotal = (int) ($byComponent->get(PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST) ?? 0);
        $monthlyOverheadTotal = (int) ($byComponent->get(PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD) ?? 0);
        $rawMaterialExtraTotal = (int) ($byComponent->get(PricingCostComponentMapping::COMPONENT_RAW_MATERIAL_HPP) ?? 0);

        return [
            'window_start' => $windowStart,
            'window_end' => $windowEnd,
            'assigned_window_total' => $directBatchTotal + $monthlyOverheadTotal + $rawMaterialExtraTotal,
            'direct_batch_total' => $directBatchTotal,
            'monthly_overhead_total' => $monthlyOverheadTotal,
            'raw_material_extra_total' => $rawMaterialExtraTotal,
        ];
    }

    /**
     * Pre-load store-wide mappings, completed productions, non-batch expenses, and 90-day spike check once per calculation run.
     */
    private function buildStoreWindowContext(?string $storeUid, array $options): array
    {
        $defaults = $this->resolveSettingsDefaults();
        $lookbackDays = max(1, (int) ($options['lookback_days'] ?? $defaults['lookback_days']));
        $marginMode = (string) ($options['margin_mode'] ?? $defaults['margin_mode']);
        $roundingStep = max(1, (int) ($options['rounding_step'] ?? $defaults['rounding_step']));
        $minChangeThreshold = max(0, (int) ($options['min_change_threshold'] ?? $defaults['min_change_threshold']));
        $targetMarginOverride = isset($options['target_margin_percent'])
            && $options['target_margin_percent'] !== null
            && $options['target_margin_percent'] !== ''
            ? round((float) $options['target_margin_percent'], 2)
            : null;

        $windowEndDate = ! empty($options['as_of_date'])
            ? Carbon::parse($options['as_of_date'])->startOfDay()
            : now()->startOfDay();
        $windowStart = $windowEndDate->copy()->subDays($lookbackDays - 1)->toDateString();
        $windowEnd = $windowEndDate->toDateString();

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

        $productions = $this->queryCompletedProductions($storeUid, $windowStart, $windowEnd)
            ->with([
                'outputs:uid,production_uid,product_uid,kuantitas,hpp_satuan,subtotal_hpp',
                'additionalCosts.expenseCategory:uid,nama',
                'additionalCosts.expense:uid,status',
            ])
            ->get();

        $totalStoreQty = 0.0;
        $productBatchesMap = [];

        foreach ($productions as $prod) {
            $batchGoodQty = (float) $prod->outputs->sum('kuantitas');
            $totalStoreQty += $batchGoodQty;

            if ($batchGoodQty <= 0) {
                continue;
            }

            foreach ($prod->outputs->groupBy('product_uid') as $pUid => $pOutputs) {
                $productGoodInBatch = (float) $pOutputs->sum('kuantitas');
                if ($productGoodInBatch <= 0) {
                    continue;
                }

                $shareRatio = $productGoodInBatch / $batchGoodQty;
                $batchAllocated = 0.0;
                $catAllocations = [];

                foreach ($prod->additionalCosts as $cost) {
                    if (! in_array($cost->expense_category_uid, $directBatchCatUids, true)) {
                        continue;
                    }
                    if ($cost->expense && $cost->expense->status === 'void') {
                        continue;
                    }

                    $portion = ((float) $cost->nominal) * $shareRatio;
                    $batchAllocated += $portion;

                    $catUid = (string) $cost->expense_category_uid;
                    if (! isset($catAllocations[$catUid])) {
                        $catAllocations[$catUid] = [
                            'expense_category_uid' => $catUid,
                            'nama' => $cost->expenseCategory?->nama ?? $cost->nama_biaya,
                            'portion' => 0.0,
                        ];
                    }
                    $catAllocations[$catUid]['portion'] += $portion;
                }

                $productBatchesMap[(string) $pUid][] = [
                    'production_uid' => $prod->uid,
                    'nomor_produksi' => $prod->nomor_produksi,
                    'product_good_qty' => $productGoodInBatch,
                    'batch_good_qty' => $batchGoodQty,
                    'batch_allocated' => $batchAllocated,
                    'cat_allocations' => $catAllocations,
                ];
            }
        }

        // Layer 1 optional non-stock supporting material expenses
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

        // Layer 3 Monthly Overhead (Non-batch active expenses / Total store good output qty)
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

        // Abnormal overhead spike detection (30d > 2x 90d baseline) — invariant across store SKUs
        $abnormalOverheadWarning = null;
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
                    $abnormalOverheadWarning = [
                        'code' => 'abnormal_overhead_spike',
                        'severity' => 'warning',
                        'message' => 'Biaya Bulanan/pcs melonjak >2x lipat dibanding rata-rata 90 hari akibat volume produksi turun. Pertimbangkan evaluasi window 90 hari.',
                        'overhead_90d_per_unit' => (int) $overhead90PerUnit,
                    ];
                }
            }
        }

        return [
            'lookback_days' => $lookbackDays,
            'window_start' => $windowStart,
            'window_end' => $windowEnd,
            'margin_mode' => $marginMode,
            'rounding_step' => $roundingStep,
            'min_change_threshold' => $minChangeThreshold,
            'target_margin_override' => $targetMarginOverride,
            'direct_batch_cat_uids' => $directBatchCatUids,
            'overhead_cat_uids' => $overheadCatUids,
            'total_store_qty' => $totalStoreQty,
            'product_batches_map' => $productBatchesMap,
            'extra_raw_per_unit' => $extraRawPerUnit,
            'raw_extra_breakdown' => array_values($rawExtraBreakdown),
            'overhead_total' => $overheadTotal,
            'overhead_per_unit' => $overheadPerUnit,
            'overhead_breakdown' => array_values($overheadBreakdown),
            'abnormal_overhead_warning' => $abnormalOverheadWarning,
        ];
    }

    /**
     * Pure in-memory calculation of one SKU's recommendation payload given store context and prefetched history.
     */
    private function computeSnapshotPayload(
        Product $product,
        ?string $storeUid,
        array $ctx,
        Collection $prefetchedSnaps,
        ?ProductPriceLog $prefetchedLog,
        ?string $userUid,
        Carbon $now
    ): array {
        $stockRec = $product->storeRecord($storeUid) ?? $product->stockPriceRecord($storeUid);
        $baseRawHpp = (int) ($stockRec->harga_beli_avg ?: $stockRec->harga_beli ?: $product->harga_beli_avg ?: $product->harga_beli ?: 0);
        $rawMaterialHpp = $baseRawHpp + $ctx['extra_raw_per_unit'];

        $totalStoreQty = $ctx['total_store_qty'];
        $batches = $ctx['product_batches_map'][$product->uid] ?? [];
        $productProductionQty = 0.0;
        $allocatedDirectTotal = 0.0;
        $directCategoryTotals = [];
        $batchBreakdown = [];

        foreach ($batches as $batch) {
            $productProductionQty += $batch['product_good_qty'];
            $allocatedDirectTotal += $batch['batch_allocated'];

            foreach ($batch['cat_allocations'] as $catUid => $catAlloc) {
                if (! isset($directCategoryTotals[$catUid])) {
                    $directCategoryTotals[$catUid] = [
                        'expense_category_uid' => $catUid,
                        'nama' => $catAlloc['nama'],
                        'allocated_total' => 0.0,
                    ];
                }
                $directCategoryTotals[$catUid]['allocated_total'] += $catAlloc['portion'];
            }

            $batchBreakdown[] = [
                'production_uid' => $batch['production_uid'],
                'nomor_produksi' => $batch['nomor_produksi'],
                'product_good_qty' => $batch['product_good_qty'],
                'batch_good_qty' => $batch['batch_good_qty'],
                'allocated_direct_cost' => (int) round($batch['batch_allocated']),
            ];
        }

        $directPerUnit = $productProductionQty > 0
            ? (int) round($allocatedDirectTotal / $productProductionQty)
            : 0;
        $overheadPerUnit = $ctx['overhead_per_unit'];
        $fullCostPerUnit = $rawMaterialHpp + $directPerUnit + $overheadPerUnit;

        $windowEnd = $ctx['window_end'];
        [$prevRawHpp, $prevFullCost] = $this->resolvePreviousCostsFromCollections(
            $prefetchedSnaps,
            $prefetchedLog,
            $windowEnd,
            $rawMaterialHpp,
            $fullCostPerUnit
        );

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

        $marginMode = $ctx['margin_mode'];
        if ($ctx['target_margin_override'] !== null) {
            $targetMarginPercent = $ctx['target_margin_override'];
        } elseif ($marginMode === ProductPriceRecommendation::MARGIN_MODE_APPLY_MASTER) {
            $targetMarginPercent = $masterMarginPercent;
        } else {
            $baselineSnapshot = $prefetchedSnaps->first(function ($s) use ($windowEnd) {
                $snapEnd = $s->window_end instanceof \DateTimeInterface
                    ? $s->window_end->format('Y-m-d')
                    : (string) $s->window_end;

                return $s->margin_mode === ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET
                    && $snapEnd < $windowEnd;
            }) ?? $prefetchedSnaps->firstWhere('margin_mode', ProductPriceRecommendation::MARGIN_MODE_PRESERVE_NET);

            $targetMarginPercent = $baselineSnapshot
                ? (float) $baselineSnapshot->target_margin_percent
                : $actualNetMarginPercent;
        }

        $warnings = [];
        if (empty($ctx['direct_batch_cat_uids']) && empty($ctx['overhead_cat_uids'])) {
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

        if ($ctx['abnormal_overhead_warning'] !== null) {
            $warnings[] = $ctx['abnormal_overhead_warning'];
        }

        $roundingStep = $ctx['rounding_step'];
        $minChangeThreshold = $ctx['min_change_threshold'];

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

        $breakdown = [
            'raw_material_hpp_base' => $baseRawHpp,
            'raw_material_extra_per_unit' => $ctx['extra_raw_per_unit'],
            'raw_material_extra_categories' => $ctx['raw_extra_breakdown'],
            'direct_batch_total_allocated' => (int) round($allocatedDirectTotal),
            'direct_batch_categories' => array_map(fn ($r) => [
                'expense_category_uid' => $r['expense_category_uid'],
                'nama' => $r['nama'],
                'allocated_total' => (int) round($r['allocated_total']),
                'per_unit' => $productProductionQty > 0 ? (int) round($r['allocated_total'] / $productProductionQty) : 0,
            ], array_values($directCategoryTotals)),
            'direct_batches' => $batchBreakdown,
            'monthly_overhead_total' => $ctx['overhead_total'],
            'monthly_overhead_categories' => $ctx['overhead_breakdown'],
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

        return [
            'store_uid' => $storeUid,
            'product_uid' => $product->uid,
            'lookback_days' => $ctx['lookback_days'],
            'window_start' => $ctx['window_start'],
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
        ];
    }

    private function resolvePreviousCostsFromCollections(
        Collection $prefetchedSnaps,
        ?ProductPriceLog $prefetchedLog,
        string $windowEnd,
        int $currentRawHpp,
        int $currentFullCost
    ): array {
        $prevSnap = $prefetchedSnaps->first(function ($s) use ($windowEnd, $currentRawHpp, $currentFullCost) {
            $snapEnd = $s->window_end instanceof \DateTimeInterface
                ? $s->window_end->format('Y-m-d')
                : (string) $s->window_end;

            return $snapEnd < $windowEnd
                || (int) $s->raw_material_hpp !== $currentRawHpp
                || (int) $s->full_cost_per_unit !== $currentFullCost;
        }) ?? $prefetchedSnaps->first();

        if ($prevSnap) {
            return [
                $prevSnap->raw_material_hpp !== null ? (int) $prevSnap->raw_material_hpp : null,
                $prevSnap->full_cost_per_unit !== null ? (int) $prevSnap->full_cost_per_unit : null,
            ];
        }

        if ($prefetchedLog) {
            $prevRaw = $prefetchedLog->harga_beli_avg_lama ?? $prefetchedLog->harga_beli_lama;

            return [$prevRaw !== null ? (int) $prevRaw : null, null];
        }

        return [null, null];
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

    /**
     * Persist explicitly supplied pricing options as global app_settings defaults (store_uid = null).
     */
    private function persistPricingDefaultSettings(array $options): void
    {
        $map = [
            'margin_mode' => AppSetting::PRICING_DEFAULT_MARGIN_MODE,
            'min_change_threshold' => AppSetting::PRICING_MIN_CHANGE_THRESHOLD,
            'rounding_step' => AppSetting::PRICING_DEFAULT_ROUNDING_STEP,
            'lookback_days' => AppSetting::PRICING_LOOKBACK_DAYS,
        ];

        $definitions = AppSetting::generalSettings();

        foreach ($map as $optionKey => $settingKey) {
            if (! array_key_exists($optionKey, $options) || $options[$optionKey] === null || $options[$optionKey] === '') {
                continue;
            }

            $value = (string) $options[$optionKey];
            AppSetting::normalizeGlobalKey($settingKey);

            $existing = AppSetting::withoutGlobalScope('store')
                ->where('key', $settingKey)
                ->whereNull('store_uid')
                ->first();

            if ($existing) {
                $existing->update(['value' => $value]);
            } else {
                $definition = $definitions[$settingKey] ?? [
                    'label' => $settingKey,
                    'description' => null,
                    'group_name' => 'general',
                ];
                $setting = new AppSetting([
                    'label' => $definition['label'] ?? null,
                    'description' => $definition['description'] ?? null,
                    'group_name' => $definition['group_name'] ?? 'general',
                    'value_type' => 'string',
                    'value' => $value,
                ]);
                $setting->key = $settingKey;
                $setting->store_uid = null;
                $setting->saveQuietly();
            }
        }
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
}
