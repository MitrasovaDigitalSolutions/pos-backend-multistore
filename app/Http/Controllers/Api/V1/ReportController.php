<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\Product;
use App\Models\PurchaseReturnSettlement;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockReceiving;
use App\Models\SupplierPayment;
use App\Models\Expense;
use App\Models\PurchaseReturn;
use App\Models\AppSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;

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
            ->selectRaw('SUM(sale_items.subtotal) as revenue')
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

        return $this->responseSuccess([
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
        ], 'Ringkasan laporan penjualan berhasil diambil.');
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $startDate = $request->filled('start_date') ? $request->date('start_date')->toDateString() : null;
        $endDate = $request->filled('end_date') ? $request->date('end_date')->toDateString() : now()->toDateString();
        $asOfDateString = $endDate;

        // Fetch all ChartOfAccounts
        $coas = \App\Models\ChartOfAccount::all()->keyBy('kode');

        $balances = [];

        // 1. Calculate operational totals per $asOfDateString using historical tables

        // Kas & Bank (1-1000) -> SUM CashLedger.amount WHERE created_at <= asOfDate
        $cashAndBank = (int) DB::table('cash_ledger')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->sum('amount');
        if (isset($coas['1-1000'])) {
            $balances['1-1000'] = $cashAndBank;
        }

        // Piutang Usaha (1-1200) -> SUM debt from sales minus debt payments, up to asOfDate
        $totalDebtIssued = (int) Sale::where('status', 'completed')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->where('debt_amount', '>', 0)
            ->sum('debt_amount');
        $totalDebtPaid = (int) DB::table('member_payments')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->sum('amount');
        // ponytail: if member_payments table doesn't exist, fallback to current Member.hutang
        if (!\Illuminate\Support\Facades\Schema::hasTable('member_payments')) {
            $piutangUsaha = (int) \App\Models\Member::query()->sum('hutang');
        } else {
            $piutangUsaha = max(0, $totalDebtIssued - $totalDebtPaid);
        }
        if (isset($coas['1-1200'])) {
            $balances['1-1200'] = $piutangUsaha;
        }

        // Persediaan (1-1300) -> last StockMovement.stok_sesudah per product before asOfDate * harga_beli
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $latestMovementSubquery = DB::table('stock_movements')
                ->select('product_uid', DB::raw('MAX(rowid) as max_id'))
                ->whereDate('created_at', '<=', $asOfDateString)
                ->groupBy('product_uid');
            $inventory = (int) DB::table('stock_movements as sm')
                ->joinSub($latestMovementSubquery, 'latest', function ($join) {
                    $join->on('sm.product_uid', '=', 'latest.product_uid')
                         ->on('sm.rowid', '=', 'latest.max_id');
                })
                ->join('products', 'sm.product_uid', '=', 'products.uid')
                ->selectRaw('COALESCE(SUM(sm.stok_sesudah * products.harga_beli), 0) as total')
                ->value('total');
        } else {
            // PostgreSQL: use DISTINCT ON
            $inventory = (int) DB::table(DB::raw('(SELECT DISTINCT ON (product_uid) product_uid, stok_sesudah FROM stock_movements WHERE DATE(created_at) <= ? ORDER BY product_uid, created_at DESC) as latest_stock'))
                ->setBindings([$asOfDateString])
                ->join('products', 'latest_stock.product_uid', '=', 'products.uid')
                ->selectRaw('COALESCE(SUM(latest_stock.stok_sesudah * products.harga_beli), 0) as total')
                ->value('total');
        }
        if (isset($coas['1-1300'])) {
            $balances['1-1300'] = $inventory;
        }

        // Hutang Usaha (2-1000) -> faktur - pembayaran - retur up to asOfDate
        $totalFaktur = (int) \App\Models\StockReceiving::query()
            ->whereDate('tanggal_terima', '<=', $asOfDateString)
            ->sum('nilai_faktur');
        $totalSupplierPaid = (int) \App\Models\SupplierPayment::query()
            ->where('status', '!=', 'void')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->sum('jumlah_bayar');
        $totalReturns = (int) \App\Models\PurchaseReturn::query()
            ->where('status', 'completed')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->sum('total_nominal');
        $hutangUsaha = max(0, $totalFaktur - $totalSupplierPaid - $totalReturns);
        if (isset($coas['2-1000'])) {
            $balances['2-1000'] = $hutangUsaha;
        }

        // Laba Rugi Berjalan (3-1300) -> Revenue - COGS - Expenses up to asOfDate
        $grossSales = (int) Sale::where('status', 'completed')
            ->whereDate('created_at', '<=', $asOfDateString)
            ->sum('subtotal');
        $totalCogs = (int) SaleItem::whereHas('sale', function (Builder $query) use ($asOfDateString) {
            $query->where('status', 'completed')->whereDate('created_at', '<=', $asOfDateString);
        })->sum(DB::raw('harga_beli * kuantitas'));
        
        $grossProfit = $grossSales - $totalCogs;
        $operationalExpenses = (int) Expense::query()
            ->whereDate('tanggal', '<=', $asOfDateString)
            ->sum('amount');
        
        $labaRugiBerjalan = $grossProfit - $operationalExpenses;
        
        if (isset($coas['3-1300'])) {
             $balances['3-1300'] = $labaRugiBerjalan;
        }

        // 2. Query manual_journal_lines grouped by chart_of_account_uid
        $manualBalances = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('manual_journal_lines')) {
            $journalLines = DB::table('manual_journal_lines')
                ->join('manual_journals', 'manual_journal_lines.manual_journal_uid', '=', 'manual_journals.uid')
                ->join('chart_of_accounts', 'manual_journal_lines.chart_of_account_uid', '=', 'chart_of_accounts.uid')
                ->where('manual_journals.transaction_date', '<=', $asOfDateString)
                ->select(
                    'chart_of_accounts.kode',
                    'chart_of_accounts.tipe',
                    'chart_of_accounts.saldo_normal',
                    DB::raw('SUM(manual_journal_lines.debit) as total_debit'),
                    DB::raw('SUM(manual_journal_lines.credit) as total_credit')
                )
                ->groupBy('chart_of_accounts.kode', 'chart_of_accounts.tipe', 'chart_of_accounts.saldo_normal')
                ->get();
                
            foreach($journalLines as $line) {
                 $balance = 0;
                 if ($line->saldo_normal === 'debit') {
                     $balance = $line->total_debit - $line->total_credit;
                 } else {
                     $balance = $line->total_credit - $line->total_debit;
                 }
                 
                 // Add to other income / expense to Laba Rugi Berjalan
                 if ($line->tipe === 'revenue') {
                     if (isset($coas['3-1300'])) {
                         $balances['3-1300'] += $balance;
                     }
                 } else if ($line->tipe === 'expense') {
                     if (isset($coas['3-1300'])) {
                         $balances['3-1300'] -= $balance;
                     }
                 } else {
                     // Assets, Liabilities, Equity (excluding Revenue/Expense which flow into Net Income)
                     $manualBalances[$line->kode] = $balance;
                 }
            }
        }

        // 3. Merge operational balances and manual journal balances
        $finalBalances = [];
        foreach ($coas as $kode => $coa) {
            $amount = 0;
            if (isset($balances[$kode])) {
                $amount += $balances[$kode];
            }
            if (isset($manualBalances[$kode])) {
                $amount += $manualBalances[$kode];
            }
            
            // Filter out 0 balances, but maybe keep headers if they have children (for simplicity, flat structure then group)
            $finalBalances[$kode] = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'amount' => $amount
            ];
        }

        // 4. Group into Assets, Liabilities, Equity
        $assets = [];
        $totalAssets = 0;
        
        $liabilities = [];
        $totalLiabilities = 0;
        
        $equity = [];
        $totalEquity = 0;

        foreach ($finalBalances as $item) {
            if ($item['tipe'] === 'asset') {
                $assets[] = $item;
                $totalAssets += $item['amount'];
            } elseif ($item['tipe'] === 'liability') {
                $liabilities[] = $item;
                $totalLiabilities += $item['amount'];
            } elseif ($item['tipe'] === 'equity') {
                $equity[] = $item;
                $totalEquity += $item['amount'];
            }
        }

        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity;

        return $this->responseSuccess([
            'as_of_date' => $asOfDateString,
            'assets' => [
                'items' => $assets,
                'total_assets' => $totalAssets,
            ],
            'liabilities' => [
                'items' => $liabilities,
                'total_liabilities' => $totalLiabilities,
            ],
            'equity' => [
                'items' => $equity,
                'total_equity' => $totalEquity,
            ],
            'is_balanced' => $totalAssets === $totalLiabilitiesAndEquity,
        ], 'Neraca berhasil diambil.');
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

        return $this->responseSuccess(array_values($chartData), 'Histori grafik penjualan berhasil diambil.');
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
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN sale_items.subtotal ELSE 0 END), 0) as total_jasa_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN sale_items.subtotal ELSE 0 END), 0) as total_product_sales")
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN (sale_items.subtotal - (sale_items.harga_beli * sale_items.kuantitas)) ELSE 0 END), 0) as total_jasa_profit")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN (sale_items.subtotal - (sale_items.harga_beli * sale_items.kuantitas)) ELSE 0 END), 0) as total_product_profit")
            ->selectRaw("COALESCE(SUM(CASE WHEN products.is_jasa THEN sale_items.kuantitas ELSE 0 END), 0) as total_jasa_quantity")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT products.is_jasa THEN sale_items.kuantitas ELSE 0 END), 0) as total_product_quantity")
            ->first();

        return $this->responseSuccess([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total_jasa_sales' => (int) $data->total_jasa_sales,
            'total_product_sales' => (int) $data->total_product_sales,
            'total_jasa_profit' => (int) $data->total_jasa_profit,
            'total_product_profit' => (int) $data->total_product_profit,
            'total_jasa_quantity' => (float) $data->total_jasa_quantity,
            'total_product_quantity' => (float) $data->total_product_quantity,
        ], 'Data penjualan jasa vs produk berhasil diambil.');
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
                DB::raw('SUM(sale_items.subtotal) as total_sales'),
                DB::raw('SUM(sale_items.subtotal - (sale_items.harga_beli * sale_items.kuantitas)) as total_profit'),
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

        return $this->responseSuccess([
            'from' => $from->toDateString(),
            'to'   => $to->toDateString(),
            'data' => $data,
        ], 'Data penjualan per kategori berhasil diambil.');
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

    private function getLabaRugiData(Request $request): array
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

        // 1. Grouped Sales
        $sales = Sale::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->select(DB::raw("{$dateExpression} as date"))
            ->selectRaw('SUM(subtotal) as subtotal')
            ->selectRaw('SUM(diskon) as diskon')
            ->groupBy('date')
            ->get()
            ->map(function ($s) use ($dateExpression, $interval) {
                // Fetch COGS of transactions completed on this date block
                $salesCreatedDateExpression = str_replace('created_at', 'sales.created_at', $dateExpression);
                $cogs = DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
                    ->where('sales.status', 'completed')
                    ->where(DB::raw($salesCreatedDateExpression), $s->date)
                    ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as total_cogs')
                    ->value('total_cogs') ?: 0;

                $carbonDate = \Carbon\Carbon::parse($s->date);
                if ($interval === 'weekly') {
                    $tanggalLabel = $carbonDate->format('d/m/Y') . ' s/d ' . $carbonDate->copy()->endOfWeek()->format('d/m/Y');
                    $noFaktur = 'W-' . $carbonDate->format('Y') . '-W' . $carbonDate->week;
                    $keterangan = 'PENJUALAN BARANG (MINGGUAN)';
                } elseif ($interval === 'monthly') {
                    $tanggalLabel = $carbonDate->translatedFormat('F Y');
                    $noFaktur = 'M-' . $carbonDate->format('Ym');
                    $keterangan = 'PENJUALAN BARANG (BULANAN)';
                } else {
                    $tanggalLabel = $carbonDate->format('d/m/Y');
                    $noFaktur = 'R43-' . $carbonDate->format('dmy') . '001';
                    $keterangan = 'PENJUALAN BARANG';
                }

                return [
                    'tanggal' => $tanggalLabel,
                    'date_raw' => $s->date,
                    'no_faktur' => $noFaktur,
                    'keterangan' => $keterangan,
                    'tipe' => 'sale',
                    'h_jual' => (int) $s->subtotal,
                    'hpp' => (int) $cogs,
                    'diskon' => (int) $s->diskon,
                    'laba_rugi' => (int) $s->subtotal - (int) $s->diskon - (int) $cogs,
                ];
            });

        // 2. Grouped Expenses
        $expenseDateExpression = str_replace('created_at', 'tanggal', $dateExpression);
        $expenses = Expense::whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->select(DB::raw("{$expenseDateExpression} as date"))
            ->selectRaw('SUM(amount) as total_amount')
            ->groupBy('date')
            ->get()
            ->map(function ($e) use ($interval) {
                $dateStr = \Carbon\Carbon::parse($e->date)->toDateString();
                $carbonDate = \Carbon\Carbon::parse($e->date);

                if ($interval === 'weekly') {
                    $tanggalLabel = $carbonDate->format('d/m/Y') . ' s/d ' . $carbonDate->copy()->endOfWeek()->format('d/m/Y');
                    $noFaktur = 'W-EXP-' . $carbonDate->format('Y') . '-W' . $carbonDate->week;
                    $keterangan = 'PENGELUARAN / BIAYA (MINGGUAN)';
                } elseif ($interval === 'monthly') {
                    $tanggalLabel = $carbonDate->translatedFormat('F Y');
                    $noFaktur = 'M-EXP-' . $carbonDate->format('Ym');
                    $keterangan = 'PENGELUARAN / BIAYA (BULANAN)';
                } else {
                    $tanggalLabel = $carbonDate->format('d/m/Y');
                    $noFaktur = 'R31-' . $carbonDate->format('dmy') . '013';
                    $keterangan = 'PENGELUARAN / BIAYA';
                }

                return [
                    'tanggal' => $tanggalLabel,
                    'date_raw' => $dateStr,
                    'no_faktur' => $noFaktur,
                    'keterangan' => $keterangan,
                    'tipe' => 'expense',
                    'h_jual' => 0,
                    'hpp' => -(int) $e->total_amount,
                    'diskon' => 0,
                    'laba_rugi' => -(int) $e->total_amount,
                ];
            });

        // 3. Merge & Sort Chronologically
        $reportData = $sales->concat($expenses)
            ->sortBy(function ($item) {
                return $item['date_raw'] . ($item['tipe'] === 'sale' ? '0' : '1');
            })
            ->values();

        $totalHJual = $sales->sum('h_jual');
        $totalHpp = $sales->sum('hpp') + $expenses->sum('hpp');
        $totalDiskon = $sales->sum('diskon');
        $totalLabaRugi = $reportData->sum('laba_rugi');

        $totalPendapatan = $totalHJual - $totalDiskon;
        $totalLabaPenjualan = (int) $sales->sum('laba_rugi');
        $totalExpensesAmount = - (int) $expenses->sum('hpp');

        return [
            'from' => $from,
            'to' => $to,
            'interval' => $interval,
            'reportData' => $reportData,
            'totalHJual' => $totalHJual,
            'totalHpp' => $totalHpp,
            'totalDiskon' => $totalDiskon,
            'totalLabaRugi' => $totalLabaRugi,
            'totalPendapatan' => $totalPendapatan,
            'totalLabaPenjualan' => $totalLabaPenjualan,
            'totalPengeluaran' => $totalExpensesAmount,
        ];
    }

    public function labaRugi(Request $request): JsonResponse
    {
        $data = $this->getLabaRugiData($request);
        return $this->responseSuccess([
            'from' => $data['from']->toDateString(),
            'to' => $data['to']->toDateString(),
            'interval' => $data['interval'],
            'report_data' => $data['reportData'],
            'total_h_jual' => $data['totalHJual'],
            'total_hpp' => $data['totalHpp'],
            'total_diskon' => $data['totalDiskon'],
            'total_laba_rugi' => $data['totalLabaRugi'],
            'total_laba_penjualan' => $data['totalLabaPenjualan'],
            'total_pengeluaran' => $data['totalPengeluaran'],
        ], 'Data laba rugi berhasil diambil.');
    }

    public function printLabaRugi(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->getLabaRugiData($request);

        $pdf = Pdf::loadView('laba-rugi-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-laba-rugi.pdf');
    }

    private function getPengeluaranData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = Expense::whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString());

        $totalAmount = (int) $query->sum('amount');

        $sortBy = $request->input('sort_by', 'tanggal');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['tanggal', 'amount'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'tanggal';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $expenses = $query->with(['category', 'cashAccount', 'user'])
                ->paginate($perPage);
        } else {
            $expenses = $query->with(['category', 'cashAccount', 'user'])
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'expenses' => $expenses,
            'totalAmount' => $totalAmount,
        ];
    }

    public function pengeluaran(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPengeluaranData($request, $paginate);

        $expensesOutput = $data['expenses'];
        if ($paginate && $data['expenses'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $expensesOutput = [
                'data' => $data['expenses']->items(),
                'meta' => [
                    'current_page' => $data['expenses']->currentPage(),
                    'last_page' => $data['expenses']->lastPage(),
                    'per_page' => $data['expenses']->perPage(),
                    'total' => $data['expenses']->total(),
                ]
            ];
        }

        return $this->responseSuccess([
            'from' => $data['from']->toDateString(),
            'to' => $data['to']->toDateString(),
            'expenses' => $expensesOutput,
            'total_amount' => $data['totalAmount'],
        ], 'Data pengeluaran berhasil diambil.');
    }

    public function printPengeluaran(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->getPengeluaranData($request);

        $pdf = Pdf::loadView('pengeluaran-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-pengeluaran.pdf');
    }

    private function getPembelianData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = StockReceiving::where('status', 'completed')
            ->whereDate('tanggal_terima', '>=', $from->toDateString())
            ->whereDate('tanggal_terima', '<=', $to->toDateString());

        // Optimize aggregate sum calculations by plucking IDs to avoid model instances loading
        $receivingIds = (clone $query)->pluck('uid');

        $totalOriginal = (int) (clone $query)->sum('nilai_faktur');
        $totalRetur = 0;
        $totalPaid = 0;
        $totalRefunds = 0;

        if (!$receivingIds->isEmpty()) {
            $totalRetur = (int) PurchaseReturn::where('status', 'completed')
                ->whereIn('stock_receiving_uid', $receivingIds)
                ->sum('total_nominal');

            $totalPaid = (int) SupplierPayment::where('status', '!=', 'void')
                ->whereIn('stock_receiving_uid', $receivingIds)
                ->sum('jumlah_bayar');

            $totalRefunds = (int) PurchaseReturnSettlement::where('status', '!=', 'void')
                ->where('resolution_type', 'refund')
                ->whereHas('purchaseReturn', function ($q) use ($receivingIds) {
                    $q->whereIn('stock_receiving_uid', $receivingIds);
                })
                ->sum('amount');
        }

        $totalNet = $totalOriginal - $totalRetur;
        $totalHutang = max(0, $totalOriginal - $totalRetur - $totalPaid + $totalRefunds);

        $includeItems = filter_var($request->input('include_items', true), FILTER_VALIDATE_BOOLEAN);
        $includePayments = filter_var($request->input('include_payments', true), FILTER_VALIDATE_BOOLEAN);

        // Define eager load relationships conditionally
        $eagerLoads = ['user', 'supplier_relationship'];
        if ($includeItems) {
            $eagerLoads[] = 'items.product';
        }
        if ($includePayments) {
            $eagerLoads['purchaseReturns'] = fn($q) => $q->where('status', 'completed')->with([
                'items.product',
                'settlements' => fn($sq) => $sq->where('status', '!=', 'void')->with('cashAccount')
            ]);
            $eagerLoads['payments'] = fn($q) => $q->where('status', '!=', 'void')->with('cashAccount');
            $eagerLoads['creditSettlements'] = fn($q) => $q->where('status', '!=', 'void')->with('purchaseReturn');
        }

        $sortBy = $request->input('sort_by', 'tanggal_terima');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['tanggal_terima', 'nilai_faktur', 'nomor_penerimaan'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'tanggal_terima';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $receivings = $query->with($eagerLoads)
                ->paginate($perPage);
        } else {
            $receivings = $query->with($eagerLoads)
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'receivings' => $receivings,
            'totalAmount' => $totalOriginal,
            'totalRetur' => $totalRetur,
            'totalNet' => $totalNet,
            'totalHutang' => $totalHutang,
            'includeItems' => $includeItems,
            'includePayments' => $includePayments,
        ];
    }

    public function pembelian(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPembelianData($request, $paginate);

        $collection = $paginate ? $data['receivings']->getCollection() : $data['receivings'];

        $formattedReceivings = $collection->map(function ($row, $index) use ($data, $paginate) {
            $rowReturned = (int) $row->purchaseReturns->sum('total_nominal');
            $rowNet = (int) ($row->nilai_faktur - $rowReturned);
            $rowHutang = (int) $row->sisa_hutang;

            $offset = 0;
            if ($paginate && $data['receivings'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
                $offset = ($data['receivings']->currentPage() - 1) * $data['receivings']->perPage();
            }

            $formattedRow = [
                'no' => $offset + $index + 1,
                'tanggal' => $row->tanggal_terima->format('d/m/Y'),
                'tanggal_raw' => $row->tanggal_terima->toDateString(),
                'no_faktur' => $row->nomor_faktur ?? $row->nomor_penerimaan,
                'supplier' => $row->supplier ?: ($row->supplier_relationship->nama ?? '-'),
                'operator' => $row->user->name ?? '-',
                'pembayaran' => $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO',
                'jumlah' => (int) $row->nilai_faktur,
                'retur' => $rowReturned,
                'total_net' => $rowNet,
                'hutang' => $rowHutang,
            ];

            if ($data['includeItems']) {
                $returnedQuantities = [];
                foreach ($row->purchaseReturns as $ret) {
                    foreach ($ret->items as $retItem) {
                        $returnedQuantities[$retItem->product_uid] = ($returnedQuantities[$retItem->product_uid] ?? 0) + $retItem->kuantitas;
                    }
                }

                $formattedRow['daftar_barang'] = $row->items->map(function ($item) use ($returnedQuantities) {
                    $retQty = $returnedQuantities[$item->product_uid] ?? 0;
                    $netQty = max(0, $item->kuantitas - $retQty);
                    return [
                        'nama_barang' => $item->product->nama ?? 'Produk Dihapus',
                        'satuan' => 'PCS',
                        'qty_beli' => (float) $item->kuantitas,
                        'qty_retur' => (float) $retQty,
                        'net_qty' => (float) $netQty,
                        'harga_beli' => (int) $item->harga_beli,
                        'subtotal_net' => (int) ($netQty * $item->harga_beli),
                    ];
                })->all();
            }

            if ($data['includePayments']) {
                $refundSettlements = [];
                foreach ($row->purchaseReturns as $ret) {
                    foreach ($ret->settlements as $settlement) {
                        if ($settlement->resolution_type === 'refund') {
                            $refundSettlements[] = $settlement;
                        }
                    }
                }

                $history = [];
                foreach ($row->payments as $payment) {
                    $history[] = [
                        'tanggal' => $payment->tanggal_bayar->format('d/m/Y'),
                        'no_pembayaran_ref' => $payment->nomor_pembayaran,
                        'metode_akun' => strtoupper($payment->metode_pembayaran) . ($payment->cashAccount ? ' (' . $payment->cashAccount->nama . ')' : ''),
                        'keterangan' => $payment->catatan ?? 'Pembayaran Supplier',
                        'jumlah_bayar' => (int) $payment->jumlah_bayar,
                    ];
                }
                foreach ($row->creditSettlements as $settlement) {
                    $history[] = [
                        'tanggal' => $settlement->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $settlement->nomor_transaksi ?? '-',
                        'metode_akun' => 'POTONG RETUR',
                        'keterangan' => 'Penyelesaian Retur: ' . ($settlement->purchaseReturn->nomor_retur ?? '-'),
                        'jumlah_bayar' => (int) $settlement->amount,
                    ];
                }
                foreach ($refundSettlements as $settlement) {
                    $history[] = [
                        'tanggal' => $settlement->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $settlement->nomor_transaksi ?? '-',
                        'metode_akun' => 'REFUND' . ($settlement->cashAccount ? ' (' . $settlement->cashAccount->nama . ')' : ''),
                        'keterangan' => 'Pengembalian Uang (Retur: ' . ($settlement->purchaseReturn->nomor_retur ?? '-') . ')',
                        'jumlah_bayar' => -(int) $settlement->amount,
                    ];
                }

                $totalPaid = (int) $row->payments->sum('jumlah_bayar');
                $totalCredits = (int) $row->creditSettlements->sum('amount');
                $totalGrossPaid = $totalPaid + $totalCredits;
                $totalRefunds = (int) collect($refundSettlements)->sum('amount');
                $totalNetPaid = $totalGrossPaid - $totalRefunds;
                $sisaHutang = (int) $row->sisa_hutang;

                $formattedRow['riwayat_pembayaran'] = [
                    'history' => $history,
                    'total_dibayar_kotor' => $totalGrossPaid,
                    'pengembalian_dana_refund' => -$totalRefunds,
                    'total_dibayar_bersih' => $totalNetPaid,
                    'sisa_hutang' => $sisaHutang,
                ];
            }

            return $formattedRow;
        });

        if ($paginate && $data['receivings'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $receivingsOutput = [
                'data' => $formattedReceivings->all(),
                'meta' => [
                    'current_page' => $data['receivings']->currentPage(),
                    'last_page' => $data['receivings']->lastPage(),
                    'per_page' => $data['receivings']->perPage(),
                    'total' => $data['receivings']->total(),
                ]
            ];
        } else {
            $receivingsOutput = $formattedReceivings;
        }

        return $this->responseSuccess([
            'from' => $data['from']->toDateString(),
            'to' => $data['to']->toDateString(),
            'receivings' => $receivingsOutput,
            'total_amount' => $data['totalAmount'],
            'total_retur' => $data['totalRetur'],
            'total_net' => $data['totalNet'],
            'total_hutang' => $data['totalHutang'],
            'include_items' => $data['includeItems'],
            'include_payments' => $data['includePayments'],
        ], 'Data pembelian berhasil diambil.');
    }

    public function printPembelian(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->getPembelianData($request);

        $pdf = Pdf::loadView('pembelian-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-pembelian.pdf');
    }

    private function getPenjualanData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = Sale::where('status', 'completed')
            ->whereDate('created_at', '>=', $from->toDateString())
            ->whereDate('created_at', '<=', $to->toDateString());

        $totalOriginal = (int) (clone $query)->sum('total');

        $includeItems = filter_var($request->input('include_items', true), FILTER_VALIDATE_BOOLEAN);

        $eagerLoads = ['user'];
        if ($includeItems) {
            $eagerLoads[] = 'items.product';
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['created_at', 'total', 'nomor_transaksi'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'created_at';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $sales = $query->with($eagerLoads)
                ->paginate($perPage);
        } else {
            $sales = $query->with($eagerLoads)
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'sales' => $sales,
            'totalAmount' => $totalOriginal,
            'includeItems' => $includeItems,
        ];
    }

    public function penjualan(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPenjualanData($request, $paginate);

        $collection = $paginate ? $data['sales']->getCollection() : $data['sales'];

        $formattedSales = $collection->map(function ($row, $index) use ($data, $paginate) {
            $offset = 0;
            if ($paginate && $data['sales'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
                $offset = ($data['sales']->currentPage() - 1) * $data['sales']->perPage();
            }

            $formattedRow = [
                'no' => $offset + $index + 1,
                'tanggal' => $row->created_at->format('d/m/Y'),
                'tanggal_raw' => $row->created_at->toDateString(),
                'no_faktur' => $row->nomor_transaksi,
                'operator' => $row->user->name ?? '-',
                'jumlah' => (int) $row->total,
            ];

            if ($data['includeItems']) {
                $formattedRow['daftar_barang'] = $row->items->map(function ($item) {
                    return [
                        'nama_barang' => $item->nama_produk ?? ($item->product->nama ?? 'Produk Dihapus'),
                        'satuan' => 'PCS',
                        'qty' => (float) $item->kuantitas,
                        'harga_jual' => (int) $item->harga_satuan,
                        'subtotal' => (int) $item->subtotal,
                    ];
                })->all();
            }

            return $formattedRow;
        });

        if ($paginate && $data['sales'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $paginationWrapper = [
                'data' => $formattedSales->all(),
                'meta' => [
                    'current_page' => $data['sales']->currentPage(),
                    'last_page' => $data['sales']->lastPage(),
                    'per_page' => $data['sales']->perPage(),
                    'total' => $data['sales']->total(),
                ]
            ];
            $salesOutput = $paginationWrapper;
        } else {
            $salesOutput = $formattedSales;
        }

        return $this->responseSuccess([
            'from' => $data['from']->toDateString(),
            'to' => $data['to']->toDateString(),
            'sales' => $salesOutput,
            'total_amount' => $data['totalAmount'],
            'include_items' => $data['includeItems'],
        ], 'Data penjualan berhasil diambil.');
    }

    public function printPenjualan(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->getPenjualanData($request);

        $pdf = Pdf::loadView('penjualan-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-penjualan.pdf');
    }

    public function printStrukKasir(Sale $sale_uid)
    {
        $settings = AppSetting::query()
        ->whereIn('key', ['app_name', 'app_address', 'app_phone'])
        ->pluck('value', 'key');

        $sale_uid->load(['items.product', 'user', 'member']);

        return response()->json([
            'sale' => $sale_uid,
            'setting' => $settings
        ]);
    }
}
