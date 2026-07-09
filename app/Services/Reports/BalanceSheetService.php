<?php

namespace App\Services\Reports;

use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BalanceSheetService
{
    public function balanceSheet(Request $request): JsonResponse
    {
        $startDate = $request->filled('start_date') ? $request->date('start_date')->toDateString() : null;
        $endDate = $request->filled('end_date') ? $request->date('end_date')->toDateString() : now()->toDateString();
        $asOfDateString = $endDate;

        // Fetch all ChartOfAccounts
        $coas = \App\Models\ChartOfAccount::all()->keyBy('kode');

        $balances = [];

        // 1. Calculate operational totals and assign to specific CoAs
        
        // Kas (1-1000) -> CashAccounts with tipe 'cash' or 'register'
        $kas = (int) CashAccount::query()
            ->whereIn('tipe', ['cash', 'register'])
            ->sum('saldo');
        if (isset($coas['1-1000'])) {
            $balances['1-1000'] = $kas;
        }

        // Bank (1-1100) -> CashAccounts with tipe 'bank'
        $bank = (int) CashAccount::query()
            ->where('tipe', 'bank')
            ->sum('saldo');
        if (isset($coas['1-1100'])) {
            $balances['1-1100'] = $bank;
        }

        // Piutang Usaha (1-1200) -> using Member hutang
        $piutangUsaha = (int) \App\Models\Member::query()->sum('hutang');
        if (isset($coas['1-1200'])) {
            $balances['1-1200'] = $piutangUsaha;
        }

        // Persediaan (1-1300) -> using Product stok * harga_beli_avg
        $inventory = (int) \App\Models\Product::query()
            ->selectRaw('COALESCE(SUM(stok * harga_beli_avg), 0) as total')
            ->value('total');
        if (isset($coas['1-1300'])) {
            $balances['1-1300'] = $inventory;
        }

        // Hutang Usaha (2-1000) -> using StockReceiving sisa_hutang (accessor)
        $hutangUsaha = (int) \App\Models\StockReceiving::query()
            ->get()
            ->filter(fn($r) => $r->sisa_hutang > 0)
            ->sum('sisa_hutang');
        if (isset($coas['2-1000'])) {
            $balances['2-1000'] = $hutangUsaha;
        }

        // Laba Rugi Berjalan (mapped to Ikhtisar Laba Rugi 3-1300 or Laba Ditahan 3-1200)
        // Revenue & COGS
        $grossSales = (int) Sale::where('status', 'completed')->sum('subtotal');
        $totalCogs = (int) SaleItem::whereHas('sale', function (Builder $query) {
            $query->where('status', 'completed');
        })->sum(DB::raw('harga_beli * kuantitas'));
        
        $grossProfit = $grossSales - $totalCogs;
        $operationalExpenses = (int) Expense::query()->sum('amount');
        
        // Initial operational Laba Rugi
        $labaRugiBerjalan = $grossProfit - $operationalExpenses;

        if (isset($coas['3-1300'])) { // Ikhtisar Laba Rugi
             $balances['3-1300'] = $labaRugiBerjalan;
        }

        // 2. Build final balances from operational calculations only
        //    Only include CoAs that have an operational calculation (skip zero/unused accounts).
        $finalBalances = [];
        foreach ($balances as $kode => $amount) {
            $coa = $coas[$kode];

            $finalBalances[$kode] = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'amount' => $amount
            ];
        }

        // 3. Group into Assets, Liabilities, Equity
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

        return response()->json([
            'data' => [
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
            ],
            'message' => 'Neraca berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
