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

        $topProducts = (clone $itemsQuery)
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
            'top_products' => $topProducts,
        ], 'Ringkasan laporan penjualan berhasil diambil.');
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $asOfDate = $request->date('as_of_date') ?? now();
        $asOfDateString = $asOfDate->toDateString();

        $cashAndBank = (int) CashAccount::query()->sum('saldo');

        $inventory = (int) Product::query()
            ->selectRaw('COALESCE(SUM(stok * harga_beli), 0) as total')
            ->value('total');

        $receivings = StockReceiving::query()
            ->where('status', 'completed')
            ->whereDate('tanggal_terima', '<=', $asOfDateString)
            ->get(['id', 'nilai_faktur']);

        $receivingIds = $receivings->pluck('id');
        $totalInvoices = (int) $receivings->sum('nilai_faktur');

        $totalPayments = $receivingIds->isEmpty()
            ? 0
            : (int) SupplierPayment::query()
                ->whereIn('stock_receiving_id', $receivingIds)
                ->where('status', '!=', 'void')
                ->whereDate('tanggal_bayar', '<=', $asOfDateString)
                ->sum('jumlah_bayar');

        $totalReturnSettlements = $receivingIds->isEmpty()
            ? 0
            : (int) PurchaseReturnSettlement::query()
                ->whereIn('target_receiving_id', $receivingIds)
                ->where('status', '!=', 'void')
                ->where('resolution_type', 'credit')
                ->whereDate('created_at', '<=', $asOfDateString)
                ->sum('amount');

        $accountsPayable = max(0, $totalInvoices - $totalPayments - $totalReturnSettlements);

        $totalAssets = $cashAndBank + $inventory;
        $totalLiabilities = $accountsPayable;
        $totalEquity = $totalAssets - $totalLiabilities;
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity;

        return $this->responseSuccess([
            'as_of_date' => $asOfDateString,
            'assets' => [
                'cash_and_bank' => $cashAndBank,
                'inventory' => $inventory,
                'total_assets' => $totalAssets,
            ],
            'liabilities' => [
                'accounts_payable' => $accountsPayable,
                'total_liabilities' => $totalLiabilities,
            ],
            'equity' => [
                'computed_equity' => $totalEquity,
                'total_equity' => $totalEquity,
            ],
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'is_balanced' => $totalAssets === $totalLiabilitiesAndEquity,
            'details' => [
                'cash_accounts_total' => $cashAndBank,
                'inventory_valuation_method' => 'stok * harga_beli',
                'supplier_invoice_total' => $totalInvoices,
                'supplier_payment_total' => $totalPayments,
                'purchase_return_credit_total' => $totalReturnSettlements,
            ],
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
