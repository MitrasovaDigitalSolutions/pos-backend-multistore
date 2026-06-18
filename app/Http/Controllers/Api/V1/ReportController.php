<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $salesQuery = Sale::where('status', 'completed');
        $this->applyFilters($salesQuery, $request);

        $itemsQuery = SaleItem::whereHas('sale', function (Builder $query) use ($request) {
            $query->where('status', 'completed');
            $this->applyFilters($query, $request);
        });

        $totalCogs = (int) (clone $itemsQuery)->sum(DB::raw('harga_beli * kuantitas'));
        $grossSales = (int) (clone $salesQuery)->sum('subtotal');
        $discountTotal = (int) (clone $salesQuery)->sum('diskon');
        $netSales = (int) (clone $salesQuery)->sum('total');

        $grossProfit = $grossSales - $discountTotal - $totalCogs;
        $profitMargin = $netSales > 0 ? round(($grossProfit / $netSales) * 100, 2) : 0.00;

        // 1. Top Products by Quantity
        $topProductsByQuantity = (clone $itemsQuery)
            ->select('nama_produk')
            ->selectRaw('SUM(kuantitas) as quantity')
            ->selectRaw('SUM(subtotal) as revenue')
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
                    'quantity' => (int) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // 2. Top Products by Profit
        $topProductsByProfit = (clone $itemsQuery)
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->where('products.is_jasa', false)
            ->select('sale_items.nama_produk')
            ->selectRaw('SUM(sale_items.kuantitas) as quantity')
            ->selectRaw('SUM(sale_items.subtotal) as revenue')
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('sale_items.nama_produk')
            ->selectRaw('(SUM(sale_items.subtotal) - SUM(sale_items.harga_beli * sale_items.kuantitas)) as profit_calc')
            ->orderByDesc('profit_calc')
            ->limit(5)
            ->get()
            ->map(function ($item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'product_name' => $item->nama_produk,
                    'quantity' => (int) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // 3. Top Categories
        $topCategories = (clone $itemsQuery)
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->selectRaw('COALESCE(categories.nama, \'Uncategorized\') as category_name')
            ->selectRaw('SUM(sale_items.kuantitas) as quantity')
            ->selectRaw('SUM(sale_items.subtotal) as revenue')
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
            ->groupBy('products.category_id', 'categories.nama')
            ->orderByDesc('quantity')
            ->limit(5)
            ->get()
            ->map(function ($item) {
                $revenue = (int) $item->revenue;
                $profit = $revenue - (int) $item->cogs;
                return [
                    'category_name' => $item->category_name,
                    'quantity' => (int) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        return $this->responseSuccess([
            'sales_count' => (int) (clone $salesQuery)->count(),
            'items_sold' => (int) (clone $itemsQuery)->sum('kuantitas'),
            'gross_sales' => $grossSales,
            'discount_total' => $discountTotal,
            'tax_total' => (int) (clone $salesQuery)->sum('pajak'),
            'net_sales' => $netSales,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'profit_margin' => $profitMargin,
            'top_products' => $topProductsByQuantity,
            'top_products_by_quantity' => $topProductsByQuantity,
            'top_products_by_profit' => $topProductsByProfit,
            'top_categories' => $topCategories,
        ], 'Ringkasan laporan penjualan berhasil diambil.');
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
        $grossSales = (int) (clone $salesQuery)->sum('subtotal');
        $discountTotal = (int) (clone $salesQuery)->sum('diskon');
        $grossProfit = $grossSales - $discountTotal - $totalCogs;
        $profitMargin = $totalSales > 0 ? round(($grossProfit / $totalSales) * 100, 2) : 0.00;

        $topProducts = (clone $itemsQuery)
            ->select('nama_produk')
            ->selectRaw('SUM(kuantitas) as quantity')
            ->selectRaw('SUM(subtotal) as revenue')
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
                    'quantity' => (int) $item->quantity,
                    'revenue' => $revenue,
                    'profit' => $profit,
                    'profit_margin' => $revenue > 0 ? round(($profit / $revenue) * 100, 2) : 0.00,
                ];
            });

        // Void count
        $voidCount = (int) Sale::where('status', 'void')
            ->whereDate('created_at', $dateString)
            ->count();

        return $this->responseSuccess([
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
        ], 'Laporan harian penjualan berhasil diambil.');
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
            ->selectRaw('SUM(subtotal) as subtotal')
            ->selectRaw('SUM(diskon) as diskon')
            ->selectRaw('SUM(total) as net_sales')
            ->groupBy('date')
            ->orderBy('date', 'asc')
            ->get()
            ->keyBy('date');

        // 2. Get daily/weekly/monthly COGS
        $salesCreatedDateExpression = str_replace('created_at', 'sales.created_at', $dateExpression);

        $cogsData = SaleItem::join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$from, $to])
            ->select(DB::raw("{$salesCreatedDateExpression} as date"))
            ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as cogs')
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

                $netSales = $sale ? (int) $sale->net_sales : 0;
                $subtotal = $sale ? (int) $sale->subtotal : 0;
                $diskon = $sale ? (int) $sale->diskon : 0;
                $totalCogs = $cogs ? (int) $cogs->cogs : 0;

                $grossProfit = $subtotal - $diskon - $totalCogs;

                $chartData[$dateStr] = [
                    'date' => $dateStr,
                    'net_sales' => $netSales,
                    'gross_profit' => $grossProfit,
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

        return $this->responseSuccess(array_values($chartData), 'Histori grafik penjualan berhasil diambil.');
    }

    private function applyFilters(Builder $query, Request $request): Builder
    {
        return $query
            ->when($request->filled('from'), function (Builder $q) use ($request) {
                $q->whereDate('created_at', '>=', $request->date('from')->toDateString());
            })
            ->when($request->filled('to'), function (Builder $q) use ($request) {
                $q->whereDate('created_at', '<=', $request->date('to')->toDateString());
            })
            ->when($request->filled('payment_method'), function (Builder $q) use ($request) {
                $q->where('metode_pembayaran', $request->string('payment_method'));
            });
    }
}
