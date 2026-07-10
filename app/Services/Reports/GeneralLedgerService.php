<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\ManualJournalLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GeneralLedgerService
{
    // ponytail: Buku Besar = general_ledger UNION manual_journal_lines (manual journals are first-class ledger entries)
    public function ledger(Request $request): JsonResponse
    {
        $endDate = $request->filled('end_date') ? $request->date('end_date')->toDateString() : now()->toDateString();
        $startDate = $request->filled('start_date') ? $request->date('start_date')->toDateString() : null;
        $accountUid = $request->filled('chart_of_account_uid') ? $request->string('chart_of_account_uid')->toString() : null;
        $perPage = min((int) $request->query('per_page', 50), 200);

        $gl = DB::table('general_ledger')
            ->select(
                'general_ledger.uid',
                'general_ledger.chart_of_account_uid',
                'general_ledger.transaction_date',
                'general_ledger.debit',
                'general_ledger.credit',
                'general_ledger.reference_type',
                'general_ledger.reference_uid',
                'general_ledger.description',
                DB::raw("'gl' as source"),
            )
            ->when($startDate, fn($q) => $q->where('transaction_date', '>=', $startDate))
            ->where('transaction_date', '<=', $endDate)
            ->when($accountUid, fn($q) => $q->where('chart_of_account_uid', $accountUid));

        $mj = DB::table('manual_journal_lines')
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->select(
                'manual_journal_lines.uid',
                'manual_journal_lines.chart_of_account_uid',
                'manual_journals.transaction_date',
                'manual_journal_lines.debit',
                'manual_journal_lines.credit',
                DB::raw("'manual_journal' as reference_type"),
                'manual_journals.uid as reference_uid',
                'manual_journal_lines.description',
                DB::raw("'manual' as source"),
            )
            ->when($startDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $startDate))
            ->where('manual_journals.transaction_date', '<=', $endDate)
            ->when($accountUid, fn($q) => $q->where('manual_journal_lines.chart_of_account_uid', $accountUid));

        $union = $gl->union($mj);

        $wrapped = DB::query()
            ->fromSub($union, 'ledger')
            ->orderBy('transaction_date')
            ->orderBy('uid');

        $paginated = $wrapped->paginate($perPage);

        $uids = collect($paginated->items())->pluck('chart_of_account_uid')->unique()->filter();
        $coas = ChartOfAccount::whereIn('uid', $uids)->get()->keyBy('uid');

        $items = collect($paginated->items())->map(function ($row) use ($coas) {
            $coa = $coas->get($row->chart_of_account_uid);

            return [
                'uid' => $row->uid,
                'transaction_date' => $row->transaction_date,
                'chart_of_account_uid' => $row->chart_of_account_uid,
                'kode' => $coa?->kode,
                'nama' => $coa?->nama,
                'saldo_normal' => $coa?->saldo_normal,
                'debit' => (float) $row->debit,
                'credit' => (float) $row->credit,
                'reference_type' => $row->reference_type,
                'reference_uid' => $row->reference_uid,
                'description' => $row->description,
                'source' => $row->source,
            ];
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
            'message' => 'Buku besar berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
