<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\ManualJournalLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BalanceSheetService
{
    public function balanceSheet(Request $request): JsonResponse
    {
        $endDate = $request->filled('as_of_date')
            ? $request->date('as_of_date')->toDateString()
            : ($request->filled('end_date') ? $request->date('end_date')->toDateString() : now()->toDateString());
        $startDate = $request->filled('start_date') ? $request->date('start_date')->toDateString() : null;

        // Real ledger: general_ledger + manual_journal_lines
        $gl = GeneralLedger::select('chart_of_account_uid', DB::raw('SUM(debit) as d'), DB::raw('SUM(credit) as c'))
            ->when($startDate, fn($q) => $q->where('transaction_date', '>=', $startDate))
            ->where('transaction_date', '<=', $endDate)
            ->groupBy('chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($startDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $startDate))
            ->where('manual_journals.transaction_date', '<=', $endDate)
            ->groupBy('manual_journal_lines.chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        $coas = ChartOfAccount::all();
        $rows = [];
        foreach ($coas as $coa) {
            $d = (float) ($gl[$coa->uid]->d ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($gl[$coa->uid]->c ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);
            $rows[$coa->uid] = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'saldo_normal' => $coa->saldo_normal,
                'debit' => $d,
                'credit' => $c,
                'amount' => $coa->saldo_normal === 'debit' ? $d - $c : $c - $d,
            ];
        }

        $assets = [];
        $liabilities = [];
        $equity = [];
        $revenue = [];
        $expense = [];
        $totalAssets = 0;
        $totalLiabilities = 0;
        $totalEquity = 0;
        $totalRevenue = 0;
        $totalExpense = 0;

        foreach ($rows as $r) {
            if ($r['tipe'] === 'asset') {
                $assets[] = $r;
                $totalAssets += $r['amount'];
            } elseif ($r['tipe'] === 'liability') {
                $liabilities[] = $r;
                $totalLiabilities += $r['amount'];
            } elseif ($r['tipe'] === 'equity') {
                $equity[] = $r;
                $totalEquity += $r['amount'];
            } elseif ($r['tipe'] === 'revenue') {
                $revenue[] = $r;
                $totalRevenue += $r['amount'];
            } elseif ($r['tipe'] === 'expense') {
                $expense[] = $r;
                $totalExpense += $r['amount'];
            }
        }

        // ponytail: extended equation A + B = K + E + R (assets + expenses = liabilities + equity + revenue)
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity + $totalRevenue;

        return response()->json([
            'data' => [
                'as_of_date' => $endDate,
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
                'revenue' => [
                    'items' => $revenue,
                    'total_revenue' => $totalRevenue,
                ],
                'expense' => [
                    'items' => $expense,
                    'total_expense' => $totalExpense,
                ],
                'is_balanced' => abs(($totalAssets + $totalExpense) - $totalLiabilitiesAndEquity) < 0.01,
            ],
            'message' => 'Neraca berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
