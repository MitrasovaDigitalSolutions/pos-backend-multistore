<?php

namespace App\Services\Reports;

use App\Models\Expense;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Reports\Traits\FiltersReports;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SummaryService
{
    use FiltersReports;

    public function summary(Request $request): JsonResponse
    {
        $salesQuery = Sale::where('status', 'completed');
        $this->applyFilters($salesQuery, $request);

        $itemsQuery = SaleItem::whereHas('sale', function (Builder $query) use ($request) {
            $query->where('status', 'completed');
            $this->applyFilters($query, $request);
        });

        $totalCogs = (int) (clone $itemsQuery)->sum(DB::raw('harga_beli * kuantitas'));
        $grossSales = (int) (clone $salesQuery)->sum(DB::raw('subtotal - diskon_grosir'));
        $discountTotal = (int) (clone $salesQuery)->sum('diskon');
        $netSales = (int) (clone $salesQuery)->sum('total');

        $grossProfit = $grossSales - $discountTotal - $totalCogs;
        $profitMargin = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 2) : 0.00;

        $startDate = $request->filled('from') ? $request->date('from')->toDateString() : now()->startOfMonth()->toDateString();
        $endDate = $request->filled('to') ? $request->date('to')->toDateString() : now()->endOfMonth()->toDateString();

        $expensesQuery = Expense::whereBetween('tanggal', [$startDate, $endDate]);

        $totalExpenses = (int) (clone $expensesQuery)->sum('amount');

        $totalRecurringExpenses = (int) (clone $expensesQuery)
            ->whereHas('category', function ($q) {
                $q->where('is_recurring', true);
            })->sum('amount');

        $totalOneTimeExpenses = (int) (clone $expensesQuery)
            ->whereHas('category', function ($q) {
                $q->where('is_recurring', false);
            })->sum('amount');

        // 1. Top Products by Quantity
        $topProductsByQuantity = (clone $itemsQuery)
            ->select('nama_produk')
            ->selectRaw('SUM(kuantitas) as quantity')
            ->selectRaw('SUM(subtotal - diskon_item) as revenue')
            ->selectRaw('SUM(harga_beli * kuantitas) as cogs')
            ->groupBy('nama_produk')
            ->orderByDesc('quantity')
            ->limit(5)
            ->get()
            ->map(function (SaleItem $item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'product_name' => $item->nama_produk,
                    'quantity' => (float) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // 2. Top Products by Profit
        $topProductsByProfit = (clone $itemsQuery)
            ->join('products', 'sale_items.product_uid', '=', 'products.uid')
            ->where('products.is_jasa', false)
            ->select('sale_items.nama_produk')
            ->selectRaw('SUM(sale_items.kuantitas) as quantity')
            ->selectRaw('SUM(sale_items.subtotal - sale_items.diskon_item) as revenue')
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('sale_items.nama_produk')
            ->selectRaw('(SUM(sale_items.subtotal - sale_items.diskon_item) - SUM(sale_items.harga_beli * sale_items.kuantitas)) as profit_calc')
            ->orderByDesc('profit_calc')
            ->limit(5)
            ->get()
            ->map(function ($item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'product_name' => $item->nama_produk,
                    'quantity' => (float) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // 3. Top Categories
        $topCategories = (clone $itemsQuery)
            ->join('products', 'sale_items.product_uid', '=', 'products.uid')
            ->leftJoin('categories', 'products.category_uid', '=', 'categories.uid')
            ->selectRaw('COALESCE(categories.nama, \'Uncategorized\') as category_name')
            ->selectRaw('SUM(sale_items.kuantitas) as quantity')
            ->selectRaw('SUM(sale_items.subtotal - sale_items.diskon_item) as revenue')
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('products.category_uid', 'categories.nama')
            ->orderByDesc('quantity')
            ->limit(5)
            ->get()
            ->map(function ($item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'category_name' => $item->category_name,
                    'quantity' => (float) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        return response()->json([
            'data' => [
                'sales_count' => (int) (clone $salesQuery)->count(),
                'items_sold' => (float) (clone $itemsQuery)->sum('kuantitas'),
                'gross_sales' => $grossSales,
                'discount_total' => $discountTotal,
                'tax_total' => (int) (clone $salesQuery)->sum('pajak'),
                'net_sales' => $netSales,
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'profit_margin' => $profitMargin,
                'total_expenses' => $totalExpenses,
                'total_recurring_expenses' => $totalRecurringExpenses,
                'total_one_time_expenses' => $totalOneTimeExpenses,
                'net_profit' => $grossProfit - $totalExpenses,
                'top_products' => $topProductsByQuantity,
                'top_products_by_quantity' => $topProductsByQuantity,
                'top_products_by_profit' => $topProductsByProfit,
                'top_categories' => $topCategories,
            ],
            'message' => 'Ringkasan laporan penjualan berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    public function daily(Request $request): JsonResponse
    {
        $date = $request->date('date') ?? now();
        $dateString = $date->toDateString();

        // Base query for today's completed transactions
        $salesQuery = Sale::where('status', 'completed')
            ->whereDate('created_at', $dateString);

        $totalSales = (int) (clone $salesQuery)->sum('total');
        $txCount = (int) (clone $salesQuery)->count();
        $avgValue = $txCount > 0 ? (int) round($totalSales / $txCount) : 0;

        // Payment method breakdown
        $paymentMethods = [
            'cash' => ['total' => 0, 'count' => 0],
            'card' => ['total' => 0, 'count' => 0],
            'split' => ['total' => 0, 'count' => 0],
        ];

        $paymentBreakdown = (clone $salesQuery)
            ->select('metode_pembayaran')
            ->selectRaw('SUM(total) as total')
            ->selectRaw('COUNT(*) as count')
            ->groupBy('metode_pembayaran')
            ->get();

        foreach ($paymentBreakdown as $breakdown) {
            $method = $breakdown->metode_pembayaran;
            if (array_key_exists($method, $paymentMethods)) {
                $paymentMethods[$method] = [
                    'total' => (int) $breakdown->total,
                    'count' => (int) $breakdown->count,
                ];
            }
        }

        // Top 10 products
        $itemsQuery = SaleItem::whereHas('sale', function (Builder $query) use ($dateString) {
            $query->where('status', 'completed')->whereDate('created_at', $dateString);
        });

        $totalCogs = (int) (clone $itemsQuery)->sum(DB::raw('harga_beli * kuantitas'));
        $grossSales = (int) (clone $salesQuery)->sum(DB::raw('subtotal - diskon_grosir'));
        $discountTotal = (int) (clone $salesQuery)->sum('diskon');
        $grossProfit = $grossSales - $discountTotal - $totalCogs;
        $profitMargin = $totalSales > 0 ? round(($grossProfit / $totalSales) * 100, 2) : 0.00;

        $topProducts = (clone $itemsQuery)
            ->select('nama_produk')
            ->selectRaw('SUM(kuantitas) as quantity')
            ->selectRaw('SUM(subtotal - diskon_item) as revenue')
            ->selectRaw('SUM(harga_beli * kuantitas) as cogs')
            ->groupBy('nama_produk')
            ->orderByDesc('quantity')
            ->limit(10)
            ->get()
            ->map(function (SaleItem $item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'product_name' => $item->nama_produk,
                    'quantity' => (float) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // Void count
        $voidCount = (int) Sale::where('status', 'void')
            ->whereDate('created_at', $dateString)
            ->count();

        return response()->json([
            'data' => [
                'date' => $dateString,
                'total_sales' => $totalSales,
                'transactions_count' => $txCount,
                'average_transaction_value' => $avgValue,
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'profit_margin' => $profitMargin,
                'payment_methods' => $paymentMethods,
                'top_products' => $topProducts,
                'void_count' => $voidCount,
            ],
            'message' => 'Laporan harian penjualan berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    public function chartHistories(Request $request): JsonResponse
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $interval = $request->input('interval', 'daily'); // daily, weekly, monthly
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            if ($interval === 'weekly') {
                $dateExpression = "date(created_at, 'weekday 0', '-6 days')";
            } elseif ($interval === 'monthly') {
                $dateExpression = "strftime('%Y-%m-01', created_at)";
            } else {
                $dateExpression = "date(created_at)";
            }
        } else {
            // postgresql
            if ($interval === 'weekly') {
                $dateExpression = "DATE(date_trunc('week', created_at))";
            } elseif ($interval === 'monthly') {
                $dateExpression = "DATE(date_trunc('month', created_at))";
            } else {
                $dateExpression = "DATE(created_at)";
            }
        }

        // 1. Get sales (subtotal, diskon, total) grouped by dateExpression
        $salesData = Sale::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->select(DB::raw("{$dateExpression} as date"))
            ->selectRaw('SUM(subtotal - diskon_grosir) as subtotal')
            ->selectRaw('SUM(diskon) as diskon')
            ->selectRaw('SUM(total) as net_sales')
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get()
            ->keyBy('date');

        // 2. Get daily/weekly/monthly COGS
        $salesCreatedDateExpression = str_replace('created_at', 'sales.created_at', $dateExpression);

        $cogsData = SaleItem::join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->select(DB::raw("{$salesCreatedDateExpression} as date"))
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        // 2b. Get daily/weekly/monthly Expenses
        $expenseDateExpression = str_replace('created_at', 'tanggal', $dateExpression);

        $expensesData = Expense::whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->select(DB::raw("{$expenseDateExpression} as date"))
            ->selectRaw('SUM(amount) as total')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        // 3. Fill in the intervals
        $chartData = [];
        $current = $from->copy();

        while ($current->lte($to)) {
            if ($interval === 'weekly') {
                $dateStr = $current->copy()->startOfWeek(\Carbon\Carbon::MONDAY)->toDateString();
            } elseif ($interval === 'monthly') {
                $dateStr = $current->copy()->startOfMonth()->toDateString();
            } else {
                $dateStr = $current->toDateString();
            }

            if (!isset($chartData[$dateStr])) {
                $sale = $salesData->get($dateStr);
                $cogs = $cogsData->get($dateStr);
                $expense = $expensesData->get($dateStr);

                $netSales = $sale ? (int) $sale->net_sales : 0;
                $subtotal = $sale ? (int) $sale->subtotal : 0;
                $diskon = $sale ? (int) $sale->diskon : 0;
                $totalCogs = $cogs ? (int) $cogs->cogs : 0;
                $totalExpenses = $expense ? (int) $expense->total : 0;

                $grossProfit = $subtotal - $diskon - $totalCogs;

                $chartData[$dateStr] = [
                    'date' => $dateStr,
                    'net_sales' => $netSales,
                    'gross_profit' => $grossProfit,
                    'expenses' => $totalExpenses,
                ];
            }

            if ($interval === 'weekly') {
                $current->addWeek();
            } elseif ($interval === 'monthly') {
                $current->addMonth();
            } else {
                $current->addDay();
            }
        }

        return response()->json([
            'data' => array_values($chartData),
            'message' => 'Histori grafik penjualan berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    public function salesJasaVsProduct(Request $request): JsonResponse
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        // Run a single aggregated query for total sales and quantities
        $data = SaleItem::join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->join('products', 'sale_items.product_uid', '=', 'products.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN (sale_items.subtotal - sale_items.diskon_item) ELSE 0 END), 0) as total_jasa_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN (sale_items.subtotal - sale_items.diskon_item) ELSE 0 END), 0) as total_product_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN ((sale_items.subtotal - sale_items.diskon_item) - (sale_items.harga_beli * sale_items.kuantitas)) ELSE 0 END), 0) as total_jasa_profit")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN ((sale_items.subtotal - sale_items.diskon_item) - (sale_items.harga_beli * sale_items.kuantitas)) ELSE 0 END), 0) as total_product_profit")
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN sale_items.kuantitas ELSE 0 END), 0) as total_jasa_quantity")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN sale_items.kuantitas ELSE 0 END), 0) as total_product_quantity")
            ->first();

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_jasa_sales' => (int) $data->total_jasa_sales,
                'total_product_sales' => (int) $data->total_product_sales,
                'total_jasa_profit' => (int) $data->total_jasa_profit,
                'total_product_profit' => (int) $data->total_product_profit,
                'total_jasa_quantity' => (float) $data->total_jasa_quantity,
                'total_product_quantity' => (float) $data->total_product_quantity,
            ],
            'message' => 'Data penjualan jasa vs produk berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    public function salesByCategory(Request $request): JsonResponse
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to   = $request->date('to')   ? $request->date('to')->endOfDay()     : now()->endOfDay();

        // Optional filter: comma-separated category UIDs
        $categoryUids = null;
        if ($request->filled('category_ids')) {
            $categoryUids = array_filter(array_map('trim', explode(',', $request->input('category_ids'))));
        }

        $query = SaleItem::join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
            ->join('products', 'sale_items.product_uid', '=', 'products.uid')
            ->leftJoin('categories', 'products.category_uid', '=', 'categories.uid')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->select(
                'categories.uid as category_uid',
                DB::raw("COALESCE(categories.nama, 'Uncategorized') as category_name"),
                DB::raw('SUM(sale_items.subtotal - sale_items.diskon_item) as total_sales'),
                DB::raw('SUM((sale_items.subtotal - sale_items.diskon_item) - (sale_items.harga_beli * sale_items.kuantitas)) as total_profit'),
                DB::raw('SUM(sale_items.kuantitas) as total_quantity')
            )
            ->groupBy('categories.uid', 'categories.nama');

        if (!empty($categoryUids)) {
            $query->whereIn('categories.uid', $categoryUids);
        }

        $rows = $query->orderByDesc('total_sales')->get();

        $grandTotal = $rows->sum('total_sales');

        $data = $rows->map(function ($row) use ($grandTotal) {
            $totalSales = (int) $row->total_sales;
            return [
                'category_uid'   => $row->category_uid,
                'category'       => $row->category_name,
                'total_sales'    => $totalSales,
                'total_profit'   => (int) $row->total_profit,
                'total_quantity' => (float) $row->total_quantity,
                'percentage_sales' => $grandTotal > 0
                    ? round(($totalSales / $grandTotal) * 100, 2)
                    : 0.00,
            ];
        });

        return response()->json([
            'data' => [
                'from' => $from->toDateString(),
                'to'   => $to->toDateString(),
                'data' => $data,
            ],
            'message' => 'Data penjualan per kategori berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
