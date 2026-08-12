<?php

namespace App\Services\Reports;

use App\Models\Expense;
use App\Models\ProductStore;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Centralized (multi-store) reporting for HQ / central management.
 *
 * Pulls and aggregates data across ALL branches (stores) regardless of the
 * per-store StoreContext global scope. Every query explicitly bypasses the
 * BelongsToStore 'store' scope, so these endpoints work without an
 * X-Store-UID header and never inherit the active store's data boundary.
 *
 * The `stores` query param (comma-separated or repeated) narrows the report
 * to specific branches; omitting it reports on every active store.
 *
 * Note: every aggregation is scoped with whereIn(store_uid, activeStoreUids),
 * so legacy rows with a NULL store_uid are intentionally excluded from totals.
 */
class CentralReportService
{
    public function overview(Request $request): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $stores = $this->resolveStores($request);
        $storeUids = $stores->pluck('uid')->all();

        // --- Consolidated sales ---
        $salesQuery = Sale::withoutGlobalScope('store')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('store_uid', $storeUids);

        $salesCount = (int) (clone $salesQuery)->count();
        $grossSales = (int) (clone $salesQuery)->sum(DB::raw('subtotal - diskon_grosir'));
        $discountTotal = (int) (clone $salesQuery)->sum('diskon');
        $taxTotal = (int) (clone $salesQuery)->sum('pajak');
        $netSales = (int) (clone $salesQuery)->sum('total');

        // --- COGS / items sold (joined items) ---
        $itemsQuery = SaleItem::withoutGlobalScope('store')
            ->join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->whereIn('sales.store_uid', $storeUids);

        $itemsSold = (float) (clone $itemsQuery)->sum('sale_items.kuantitas');
        $totalCogs = (int) (clone $itemsQuery)->sum(DB::raw('sale_items.harga_beli * sale_items.kuantitas'));

        $grossProfit = $grossSales - $discountTotal - $totalCogs;
        $profitMargin = $netSales > 0 ? (float) round(($grossProfit / $netSales) * 100, 2) : 0.0;

        // --- Expenses (exclude voided) ---
        // whereDate (not whereBetween) because tanggal is stored with a time part.
        $expensesQuery = Expense::withoutGlobalScope('store')
            ->where('status', '!=', 'void')
            ->whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->whereIn('store_uid', $storeUids);

        $totalExpenses = (int) (clone $expensesQuery)->sum('amount');
        $recurringExpenses = (int) (clone $expensesQuery)
            ->whereHas('category', fn ($q) => $q->where('is_recurring', true))->sum('amount');
        $oneTimeExpenses = (int) (clone $expensesQuery)
            ->whereHas('category', fn ($q) => $q->where('is_recurring', false))->sum('amount');

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'stores_count' => $stores->count(),
                'sales_count' => $salesCount,
                'items_sold' => $itemsSold,
                'gross_sales' => $grossSales,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'net_sales' => $netSales,
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'profit_margin' => $profitMargin,
                'total_expenses' => $totalExpenses,
                'total_recurring_expenses' => $recurringExpenses,
                'total_one_time_expenses' => $oneTimeExpenses,
                'net_profit' => $grossProfit - $totalExpenses,
                'stores' => $this->perStoreBreakdown($stores, $from, $to),
            ],
            'message' => 'Ringkasan laporan terpusat berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Per-branch comparison table (sales KPI + current inventory snapshot).
     */
    public function storesComparison(Request $request): JsonResponse
    {
        $data = $this->getStoresComparisonData($request);

        return response()->json([
            'data' => [
                'from' => $data['from']->toDateString(),
                'to' => $data['to']->toDateString(),
                'stores' => $data['stores'],
                'totals' => $data['totals'],
            ],
            'message' => 'Perbandingan antar cabang berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Data payload for the per-store comparison table, shared by the JSON
     * endpoint and the PDF print. from/to are Carbon so views can format them.
     */
    public function getStoresComparisonData(Request $request): array
    {
        [$from, $to] = $this->dateRange($request);
        $stores = $this->resolveStores($request);
        $storeUids = $stores->pluck('uid')->all();

        // Single inventory query, reused for every row (avoids N+1).
        $inventory = $this->inventoryByStore($storeUids);

        $rows = collect($this->perStoreBreakdown($stores, $from, $to))
            ->map(function (array $row) use ($inventory) {
                $inventoryRow = $inventory->get($row['store_uid']);
                return array_merge($row, [
                    'average_transaction_value' => $row['sales_count'] > 0
                        ? (int) round($row['net_sales'] / $row['sales_count'])
                        : 0,
                    'stock_value' => (int) ($inventoryRow->stock_value ?? 0),
                    'total_stock_qty' => (float) ($inventoryRow->total_qty ?? 0),
                    'sku_count' => (int) ($inventoryRow->sku_count ?? 0),
                ]);
            })
            ->sortByDesc('net_sales')
            ->values()
            ->all();

        return [
            'from' => $from,
            'to' => $to,
            'stores' => $rows,
            'totals' => [
                'sales_count' => (int) collect($rows)->sum('sales_count'),
                'net_sales' => (int) collect($rows)->sum('net_sales'),
                'gross_profit' => (int) collect($rows)->sum('gross_profit'),
                'total_expenses' => (int) collect($rows)->sum('total_expenses'),
                'net_profit' => (int) collect($rows)->sum('net_profit'),
                'stock_value' => (int) collect($rows)->sum('stock_value'),
            ],
        ];
    }

    /**
     * Consolidated sales trend across the selected stores, optionally broken
     * down per store (`by_store=true`).
     */
    public function salesTrend(Request $request): JsonResponse
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();
        $interval = in_array($request->input('interval'), ['weekly', 'monthly'], true)
            ? $request->input('interval')
            : 'daily';
        $byStore = filter_var($request->input('by_store', false), FILTER_VALIDATE_BOOLEAN);

        $stores = $this->resolveStores($request);
        $storeUids = $stores->pluck('uid')->all();
        $driver = DB::connection()->getDriverName();

        $salesDateExpression = $this->intervalDateExpression('created_at', $interval, $driver);
        $itemsDateExpression = $this->intervalDateExpression('sales.created_at', $interval, $driver);
        $expenseDateExpression = $this->intervalDateExpression('tanggal', $interval, $driver);

        // 1. Sales per bucket
        $salesQuery = Sale::withoutGlobalScope('store')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('store_uid', $storeUids)
            ->select(DB::raw("{$salesDateExpression} as date"))
            ->selectRaw('SUM(subtotal - diskon_grosir) as subtotal')
            ->selectRaw('SUM(diskon) as diskon')
            ->selectRaw('SUM(total) as net_sales');

        // 2. COGS per bucket
        $cogsQuery = SaleItem::withoutGlobalScope('store')
            ->join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->whereIn('sales.store_uid', $storeUids)
            ->select(DB::raw("{$itemsDateExpression} as date"))
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs');

        // 3. Expenses per bucket (exclude voided)
        $expensesQuery = Expense::withoutGlobalScope('store')
            ->where('status', '!=', 'void')
            ->whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->whereIn('store_uid', $storeUids)
            ->select(DB::raw("{$expenseDateExpression} as date"))
            ->selectRaw('SUM(amount) as total');

        if ($byStore) {
            $salesQuery->addSelect('store_uid')->groupBy(['store_uid', 'date']);
            $cogsQuery->addSelect('sales.store_uid as store_uid')->groupBy(['sales.store_uid', 'date']);
            $expensesQuery->addSelect('store_uid')->groupBy(['store_uid', 'date']);
        } else {
            $salesQuery->groupBy('date');
            $cogsQuery->groupBy('date');
            $expensesQuery->groupBy('date');
        }

        $salesRows = $salesQuery->orderBy('date')->get();
        $cogsRows = $cogsQuery->orderBy('date')->get();
        $expenseRows = $expensesQuery->orderBy('date')->get();

        $series = $this->buildSeries(
            $from,
            $to,
            $interval,
            $salesRows->keyBy('date'),
            $cogsRows->keyBy('date'),
            $expenseRows->keyBy('date')
        );

        $storeSeries = [];
        if ($byStore) {
            $salesByStore = $salesRows->groupBy('store_uid');
            $cogsByStore = $cogsRows->groupBy('store_uid');
            $expenseByStore = $expenseRows->groupBy('store_uid');

            foreach ($stores as $store) {
                $storeSeries[] = [
                    'store_uid' => $store->uid,
                    'store_name' => $store->nama,
                    'data' => $this->buildSeries(
                        $from,
                        $to,
                        $interval,
                        $salesByStore->get($store->uid, collect())->keyBy('date'),
                        $cogsByStore->get($store->uid, collect())->keyBy('date'),
                        $expenseByStore->get($store->uid, collect())->keyBy('date')
                    ),
                ];
            }
        }

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'interval' => $interval,
                'series' => $series,
                'by_store' => $byStore,
                'stores' => $storeSeries,
            ],
            'message' => 'Tren penjualan terpusat berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Inventory snapshot (stock value, qty, SKU count) per branch.
     */
    public function inventory(Request $request): JsonResponse
    {
        $stores = $this->resolveStores($request);
        $storeUids = $stores->pluck('uid')->all();

        $inventory = $this->inventoryByStore($storeUids);

        $rows = $stores
            ->map(function (Store $store) use ($inventory) {
                $row = $inventory->get($store->uid);
                return [
                    'store_uid' => $store->uid,
                    'store_name' => $store->nama,
                    'is_central' => (bool) $store->is_central,
                    'stock_value' => (int) round((float) ($row->stock_value ?? 0)),
                    'total_qty' => (float) ($row->total_qty ?? 0),
                    'sku_count' => (int) ($row->sku_count ?? 0),
                ];
            })
            ->sortByDesc('stock_value')
            ->values();

        return response()->json([
            'data' => [
                'stores' => $rows->all(),
                'totals' => [
                    'stores_count' => $rows->count(),
                    'stock_value' => (int) $rows->sum('stock_value'),
                    'total_qty' => (float) $rows->sum('total_qty'),
                    'sku_count' => (int) $rows->sum('sku_count'),
                ],
            ],
            'message' => 'Nilai stok per cabang berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
    public function productsPerStore(Request $request): JsonResponse
    {
        $data = $this->getProductsPerStoreData($request);

        return response()->json([
            'data' => [
                'stores' => $data['stores'],
                'totals' => $data['totals'],
            ],
            'message' => 'Daftar produk per cabang berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
    public function getProductsPerStoreData(Request $request): array
    {
        $stores = $this->resolveStores($request);
        $storeUids = $stores->pluck('uid')->all();

        // Single query for every branch — no stok > 0 filter, no is_jasa filter.
        $rows = ProductStore::withoutGlobalScope('store')
            ->join('products', 'product_stores.product_uid', '=', 'products.uid')
            ->whereIn('product_stores.store_uid', $storeUids)
            ->orderBy('products.nama')
            ->get([
                'product_stores.store_uid',
                'product_stores.stok',
                'product_stores.harga_beli',
                'product_stores.harga_jual',
                'product_stores.status',
                'products.uid as product_uid',
                'products.nama',
                'products.barcode',
                'products.merek',
                'products.is_jasa',
            ])
            ->groupBy('store_uid');

        $storeRows = $stores
            ->map(function (Store $store) use ($rows) {
                $items = ($rows->get($store->uid) ?? collect())
                    ->map(function ($row) {
                        $stok = (float) $row->stok;
                        $hargaBeli = (int) $row->harga_beli;

                        return [
                            'product_uid' => $row->product_uid,
                            'nama' => $row->nama,
                            'barcode' => $row->barcode,
                            'merek' => $row->merek,
                            'is_jasa' => (bool) $row->is_jasa,
                            'status' => $row->status,
                            'stok' => $stok,
                            'harga_beli' => $hargaBeli,
                            'harga_jual' => (int) $row->harga_jual,
                            'nilai_stok' => (int) round($stok * $hargaBeli),
                        ];
                    })
                    ->values();

                return [
                    'store_uid' => $store->uid,
                    'store_name' => $store->nama,
                    'is_central' => (bool) $store->is_central,
                    'products' => $items,
                    'totals' => [
                        'sku_count' => $items->count(),
                        'total_qty' => (float) $items->sum('stok'),
                        'stock_value' => (int) $items->sum('nilai_stok'),
                    ],
                ];
            })
            ->values()
            ->all();

        return [
            'stores' => $storeRows,
            'totals' => [
                'stores_count' => count($storeRows),
                'sku_count' => (int) collect($storeRows)->sum(fn (array $s) => $s['totals']['sku_count']),
                'total_qty' => (float) collect($storeRows)->sum(fn (array $s) => $s['totals']['total_qty']),
                'stock_value' => (int) collect($storeRows)->sum(fn (array $s) => $s['totals']['stock_value']),
            ],
        ];
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Active stores, narrowed to the `stores` request param when provided.
     */
    private function resolveStores(Request $request): Collection
    {
        $query = Store::where('is_active', true);

        $requested = $this->requestedStoreUids($request);
        if (!empty($requested)) {
            $query->whereIn('uid', $requested);
        }

        return $query->orderByDesc('is_central')->orderBy('nama')->get();
    }

    private function requestedStoreUids(Request $request): array
    {
        $raw = $request->input('stores');
        if (empty($raw)) {
            return [];
        }

        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map('trim', $parts)));
    }

    private function dateRange(Request $request): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->startOfMonth()->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }

    /**
     * Per-store KPI rows for the given period (sales, profit, expenses).
     */
    private function perStoreBreakdown(Collection $stores, Carbon $from, Carbon $to): array
    {
        $storeUids = $stores->pluck('uid')->all();

        $sales = Sale::withoutGlobalScope('store')
            ->where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('store_uid', $storeUids)
            ->select('store_uid')
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw('SUM(subtotal - diskon_grosir) as gross_sales')
            ->selectRaw('SUM(diskon) as discount_total')
            ->selectRaw('SUM(total) as net_sales')
            ->groupBy('store_uid')
            ->get()
            ->keyBy('store_uid');

        $cogs = SaleItem::withoutGlobalScope('store')
            ->join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->whereIn('sales.store_uid', $storeUids)
            ->select('sales.store_uid')
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('sales.store_uid')
            ->get()
            ->keyBy('store_uid');

        $expenses = Expense::withoutGlobalScope('store')
            ->where('status', '!=', 'void')
            ->whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->whereIn('store_uid', $storeUids)
            ->select('store_uid')
            ->selectRaw('SUM(amount) as total_expenses')
            ->groupBy('store_uid')
            ->get()
            ->keyBy('store_uid');

        return $stores
            ->map(function (Store $store) use ($sales, $cogs, $expenses) {
                $saleRow = $sales->get($store->uid);
                $cogsRow = $cogs->get($store->uid);
                $expenseRow = $expenses->get($store->uid);

                $grossSales = (int) ($saleRow->gross_sales ?? 0);
                $discount = (int) ($saleRow->discount_total ?? 0);
                $netSales = (int) ($saleRow->net_sales ?? 0);
                $cogsValue = (int) ($cogsRow->cogs ?? 0);
                $expenseValue = (int) ($expenseRow->total_expenses ?? 0);
                $grossProfit = $grossSales - $discount - $cogsValue;

                return [
                    'store_uid' => $store->uid,
                    'store_name' => $store->nama,
                    'is_central' => (bool) $store->is_central,
                    'sales_count' => (int) ($saleRow->sales_count ?? 0),
                    'net_sales' => $netSales,
                    'gross_profit' => $grossProfit,
                    'profit_margin' => $netSales > 0 ? (float) round(($grossProfit / $netSales) * 100, 2) : 0.0,
                    'total_expenses' => $expenseValue,
                    'net_profit' => $grossProfit - $expenseValue,
                ];
            })
            ->sortByDesc('net_sales')
            ->values()
            ->all();
    }

    /**
     * Current inventory aggregation per store (products only, services excluded).
     */
    private function inventoryByStore(array $storeUids): Collection
    {
        return ProductStore::withoutGlobalScope('store')
            ->join('products', 'product_stores.product_uid', '=', 'products.uid')
            ->where('products.is_jasa', false)
            ->whereIn('product_stores.store_uid', $storeUids)
            ->select('product_stores.store_uid')
            ->selectRaw('SUM(product_stores.stok * product_stores.harga_beli) as stock_value')
            ->selectRaw('SUM(product_stores.stok) as total_qty')
            ->selectRaw('COUNT(DISTINCT product_stores.product_uid) as sku_count')
            ->groupBy('product_stores.store_uid')
            ->get()
            ->keyBy('store_uid');
    }

    /**
     * Portability: date-truncation expression per driver/interval.
     */
    private function intervalDateExpression(string $column, string $interval, string $driver): string
    {
        if ($driver === 'sqlite') {
            if ($interval === 'weekly') {
                return "date({$column}, 'weekday 0', '-6 days')";
            }
            if ($interval === 'monthly') {
                return "strftime('%Y-%m-01', {$column})";
            }

            return "date({$column})";
        }

        // postgresql
        if ($interval === 'weekly') {
            return "DATE(date_trunc('week', {$column}))";
        }
        if ($interval === 'monthly') {
            return "DATE(date_trunc('month', {$column}))";
        }

        return "DATE({$column})";
    }

    /**
     * Bucket key (date string) used both for DB grouping and PHP padding.
     */
    private function bucketKey(Carbon $current, string $interval): string
    {
        if ($interval === 'weekly') {
            return $current->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        }
        if ($interval === 'monthly') {
            return $current->copy()->startOfMonth()->toDateString();
        }

        return $current->toDateString();
    }

    private function advance(Carbon $current, string $interval): void
    {
        if ($interval === 'weekly') {
            $current->addWeek();
        } elseif ($interval === 'monthly') {
            $current->addMonth();
        } else {
            $current->addDay();
        }
    }

    /**
     * Pads a date-bucket map into a contiguous series for charts.
     */
    private function buildSeries(
        Carbon $from,
        Carbon $to,
        string $interval,
        Collection $salesMap,
        Collection $cogsMap,
        Collection $expenseMap
    ): array {
        $data = [];
        $current = $from->copy();

        while ($current->lte($to)) {
            $key = $this->bucketKey($current, $interval);

            if (!isset($data[$key])) {
                $sale = $salesMap->get($key);
                $cogs = $cogsMap->get($key);
                $expense = $expenseMap->get($key);

                $netSales = $sale ? (int) $sale->net_sales : 0;
                $subtotal = $sale ? (int) $sale->subtotal : 0;
                $discount = $sale ? (int) $sale->diskon : 0;
                $totalCogs = $cogs ? (int) $cogs->cogs : 0;
                $totalExpenses = $expense ? (int) $expense->total : 0;

                $data[$key] = [
                    'date' => $key,
                    'net_sales' => $netSales,
                    'gross_profit' => $subtotal - $discount - $totalCogs,
                    'expenses' => $totalExpenses,
                ];
            }

            $this->advance($current, $interval);
        }

        return array_values($data);
    }
}
