<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\ManualJournalLine;
use App\Models\TransactionCoaMapping;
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

        // ponytail: operational rows reference their mapping; group by the resolved CoA
        // (COALESCE of mapping CoA vs direct CoA), then fold into per-CoA buckets in PHP.
        $gl = GeneralLedger::select(
                DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                DB::raw('SUM(debit) as d'),
                DB::raw('SUM(credit) as c')
            )
            ->when($startDate, fn($q) => $q->where('transaction_date', '>=', $startDate))
            ->whereDate('transaction_date', '<=', $endDate)
            ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
            ->get();

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($startDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $startDate))
            ->whereDate('manual_journals.transaction_date', '<=', $endDate)
            ->where('manual_journals.status', 'posted')
            ->groupBy('manual_journal_lines.chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        // mapping uid -> current CoA uid
        $mappingMap = TransactionCoaMapping::pluck('chart_of_account_uid', 'uid')->toArray();

        $glByCoa = [];
        foreach ($gl as $row) {
            // coa_key is either a mapping uid (resolve) or a direct CoA uid (manual/opening)
            $coaUid = $mappingMap[$row->coa_key] ?? $row->coa_key;
            if (!isset($glByCoa[$coaUid])) {
                $glByCoa[$coaUid] = ['d' => 0, 'c' => 0];
            }
            $glByCoa[$coaUid]['d'] += (float) $row->d;
            $glByCoa[$coaUid]['c'] += (float) $row->c;
        }

        $coas = ChartOfAccount::all();
        $rows = [];
        foreach ($coas as $coa) {
            $d = (float) ($glByCoa[$coa->uid]['d'] ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($glByCoa[$coa->uid]['c'] ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);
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
