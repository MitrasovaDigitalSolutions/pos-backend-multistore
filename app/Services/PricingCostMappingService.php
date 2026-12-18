<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PricingCostComponentMapping;
use App\Models\ProductPriceRecommendation;
use App\Support\StoreContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PricingCostMappingService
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
     * Load the 3 hardcoded pricing cost layers, mapped categories per layer, and unassigned drawer.
     */
    public function getBoard(?string $storeUid, int $lookbackDays = 30, ?string $asOfDate = null): array
    {
        $endDate = $asOfDate ? Carbon::parse($asOfDate)->toDateString() : now()->toDateString();
        $startDate = Carbon::parse($endDate)->subDays(max(1, $lookbackDays) - 1)->toDateString();

        $categoriesQuery = ExpenseCategory::withoutGlobalScope('store')->with(['coa:uid,kode,nama']);
        if (StoreContext::enabled() && $storeUid !== null) {
            $categoriesQuery->where('store_uid', $storeUid);
        }
        $categories = $categoriesQuery->orderBy('nama')->get();

        $expenseQuery = Expense::withoutGlobalScope('store')
            ->select('expense_category_uid', DB::raw('SUM(amount) as total_amount'))
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'void');
            })
            ->whereDate('tanggal', '>=', $startDate)
            ->whereDate('tanggal', '<=', $endDate);

        if (StoreContext::enabled() && $storeUid !== null) {
            $expenseQuery->where('store_uid', $storeUid);
        }

        $categoryTotals = $expenseQuery->groupBy('expense_category_uid')
            ->pluck('total_amount', 'expense_category_uid')
            ->map(fn ($v) => (int) $v);

        $mappingsQuery = PricingCostComponentMapping::withoutGlobalScope('store')
            ->where('is_active', true);
        if ($storeUid !== null) {
            $mappingsQuery->where('store_uid', $storeUid);
        } else {
            $mappingsQuery->whereNull('store_uid');
        }
        $mappings = $mappingsQuery->get()->keyBy('expense_category_uid');

        $grouped = [
            PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST => [],
            PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD => [],
            PricingCostComponentMapping::COMPONENT_RAW_MATERIAL_HPP => [],
        ];
        $unassigned = [];

        $assignedCount = 0;
        $assigned30dTotal = 0;
        $unassigned30dTotal = 0;

        foreach ($categories as $cat) {
            $total30d = (int) ($categoryTotals->get($cat->uid) ?? 0);
            $mapping = $mappings->get($cat->uid);

            $chip = [
                'expense_category_uid' => $cat->uid,
                'nama' => $cat->nama,
                'keterangan' => $cat->keterangan,
                'is_recurring' => (bool) $cat->is_recurring,
                'coa' => $cat->coa ? [
                    'uid' => $cat->coa->uid,
                    'kode' => $cat->coa->kode,
                    'nama' => $cat->coa->nama,
                ] : null,
                'amount_window' => $total30d,
                'cost_component' => $mapping?->cost_component,
                'catatan' => $mapping?->catatan,
            ];

            if ($mapping && isset($grouped[$mapping->cost_component])) {
                $grouped[$mapping->cost_component][] = $chip;
                $assignedCount++;
                $assigned30dTotal += $total30d;
            } else {
                $unassigned[] = $chip;
                $unassigned30dTotal += $total30d;
            }
        }

        $components = [];
        foreach (PricingCostComponentMapping::componentDefinitions() as $def) {
            $items = $grouped[$def['key']] ?? [];
            $sum = array_sum(array_column($items, 'amount_window'));
            $components[] = array_merge($def, [
                'categories_count' => count($items),
                'amount_window' => $sum,
                'categories' => $items,
            ]);
        }

        $totalCategories = $categories->count();
        $unassignedCount = count($unassigned);
        $progressPercent = $totalCategories > 0
            ? (int) round(($assignedCount / $totalCategories) * 100)
            : 0;

        return [
            'lookback_days' => $lookbackDays,
            'window_start' => $startDate,
            'window_end' => $endDate,
            'summary' => [
                'total_layers' => 3,
                'total_categories' => $totalCategories,
                'assigned_count' => $assignedCount,
                'unassigned_count' => $unassignedCount,
                'progress_percent' => $progressPercent,
                'assigned_window_total' => $assigned30dTotal,
                'unassigned_window_total' => $unassigned30dTotal,
            ],
            'components' => $components,
            'unassigned_categories' => $unassigned,
        ];
    }

    /**
     * Atomically assign, move, or unassign expense categories to the 3 hardcoded pricing layers.
     */
    public function syncMappings(?string $storeUid, array $mappings, ?string $userUid): array
    {
        DB::transaction(function () use ($storeUid, $mappings, $userUid) {
            foreach ($mappings as $item) {
                $categoryUid = $item['expense_category_uid'];
                $component = $item['cost_component'] ?? null;
                $catatan = $item['catatan'] ?? null;

                $existingQuery = PricingCostComponentMapping::withoutGlobalScope('store')
                    ->where('expense_category_uid', $categoryUid);
                if ($storeUid !== null) {
                    $existingQuery->where('store_uid', $storeUid);
                } else {
                    $existingQuery->whereNull('store_uid');
                }
                $existing = $existingQuery->first();

                if ($component === null || $component === '') {
                    if ($existing) {
                        $existing->delete();
                    }
                    continue;
                }

                if ($existing) {
                    $existing->update([
                        'cost_component' => $component,
                        'is_active' => true,
                        'catatan' => $catatan,
                        'updated_by_uid' => $userUid,
                    ]);
                } else {
                    $mapping = new PricingCostComponentMapping([
                        'store_uid' => $storeUid,
                        'expense_category_uid' => $categoryUid,
                        'cost_component' => $component,
                        'is_active' => true,
                        'catatan' => $catatan,
                        'created_by_uid' => $userUid,
                        'updated_by_uid' => $userUid,
                    ]);
                    // Keep explicit null store_uid in single-store mode even if StoreContext were ever partially bound
                    $mapping->saveQuietly();
                }
            }

            // Invalidate existing calculated snapshots for this store so pricing reflects new mapping immediately
            $expireQuery = ProductPriceRecommendation::withoutGlobalScope('store')
                ->where('status', ProductPriceRecommendation::STATUS_CALCULATED)
                ->where('expires_at', '>', now());
            if ($storeUid !== null) {
                $expireQuery->where('store_uid', $storeUid);
            } else {
                $expireQuery->whereNull('store_uid');
            }
            $expireQuery->update(['expires_at' => now()]);
        });

        ActivityLog::log(
            'update_pricing_cost_mappings',
            'Memperbarui pemetaan kategori pengeluaran ke lapisan komponen biaya harga.',
            null,
            ['count' => count($mappings)]
        );

        return $this->getBoard($storeUid);
    }
}
