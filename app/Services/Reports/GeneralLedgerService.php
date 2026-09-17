<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\ManualJournalLine;
use App\Models\TransactionCoaMapping;
use App\Support\StoreContext;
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

        // ponytail: reference_type/search filter the underlying queries (both have those columns);
        // sort is applied in SQL on the wrapped UNION subquery (deterministic pagination) using the
        // whitelisted $sortBy/$sortOrder plus a created_at tiebreaker. Default sort = transaction_date
        // (business date; manual_journals.transaction_date is now datetime so same-day entries order by time).
        $allowedSort = ['kode', 'source', 'created_at', 'transaction_date', 'debit', 'credit', 'description', 'reference_type', 'chart_of_account_uid'];
        $sortBy = $request->input('sort_by', 'transaction_date');
        $sortBy = in_array($sortBy, $allowedSort) ? $sortBy : 'transaction_date';
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $referenceType = $request->filled('reference_type') ? $request->string('reference_type')->toString() : null;
        $search = $request->filled('search') ? $request->string('search')->toString() : null;

        // ponytail: join transaction_coa_mappings so the COA filter resolves through
        // tcm.chart_of_account_uid instead of comparing transaction_coa_mapping_uid (a mapping PK)
        // against chart_of_accounts.uid (a different table's PK). Display resolution still in PHP.
        $storeUid = StoreContext::uid();

        $gl = DB::table('general_ledger')
            ->leftJoin('transaction_coa_mappings as tcm', 'general_ledger.transaction_coa_mapping_uid', '=', 'tcm.uid')
            ->select(
                'general_ledger.uid',
                'general_ledger.transaction_coa_mapping_uid',
                'general_ledger.chart_of_account_uid',
                'general_ledger.transaction_date',
                'general_ledger.debit',
                'general_ledger.credit',
                'general_ledger.reference_type',
                'general_ledger.reference_uid',
                'general_ledger.description',
                'general_ledger.created_at',
                DB::raw("'gl' as source"),
            )
            ->when($storeUid, fn($q) => $q->where('general_ledger.store_uid', $storeUid))
            ->whereNotNull('general_ledger.balance_reference_uid')
            ->when($startDate, fn($q) => $q->where('transaction_date', '>=', $startDate))
            ->whereDate('transaction_date', '<=', $endDate)
            ->when($accountUid, fn($q) => $q->whereRaw('COALESCE(tcm.chart_of_account_uid, general_ledger.chart_of_account_uid) = ?', [$accountUid]))
            ->when($referenceType, fn($q) => $q->where('reference_type', $referenceType))
            ->when($search, fn($q) => $q->where('description', 'like', '%' . $search . '%'));

        $mj = DB::table('manual_journal_lines')
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($storeUid, fn($q) => $q->where('manual_journals.store_uid', $storeUid))
            ->select(
                'manual_journal_lines.uid',
                DB::raw('NULL as transaction_coa_mapping_uid'),
                'manual_journal_lines.chart_of_account_uid',
                'manual_journals.transaction_date',
                'manual_journal_lines.debit',
                'manual_journal_lines.credit',
                DB::raw("'manual_journal' as reference_type"),
                'manual_journals.uid as reference_uid',
                'manual_journal_lines.description',
                'manual_journals.created_at',
                DB::raw("'manual' as source"),
            )
            ->when($startDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $startDate))
            ->whereDate('manual_journals.transaction_date', '<=', $endDate)
            ->where('manual_journals.status', 'posted')
            ->when($accountUid, fn($q) => $q->where('manual_journal_lines.chart_of_account_uid', $accountUid))
            ->when($search, fn($q) => $q->where('manual_journal_lines.description', 'like', '%' . $search . '%'));

        $union = $gl->union($mj);

        $wrapped = DB::query()
            ->fromSub($union, 'ledger')
            ->orderBy($sortBy, $sortOrder);

        if ($sortBy !== 'created_at') {
            $wrapped->orderBy('created_at', $sortOrder);
        }

        $wrapped->orderBy('uid', $sortOrder);

        $paginated = $wrapped->paginate($perPage);

        // mapping uid -> current CoA uid (operational rows resolve through this)
        $mappingMap = TransactionCoaMapping::pluck('chart_of_account_uid', 'uid')->toArray();

        $items = collect($paginated->items())->map(function ($row) use ($mappingMap) {
            $coaUid = $row->transaction_coa_mapping_uid
                ? ($mappingMap[$row->transaction_coa_mapping_uid] ?? $row->chart_of_account_uid)
                : $row->chart_of_account_uid;
            $row->resolved_coa_uid = $coaUid;

            return $row;
        });

        $coaUids = $items->pluck('resolved_coa_uid')->unique()->filter();
        $coas = ChartOfAccount::whereIn('uid', $coaUids)->get()->keyBy('uid');

        $items = $items->map(function ($row) use ($coas) {
            $coa = $coas->get($row->resolved_coa_uid);

            return [
                'uid' => $row->uid,
                'transaction_date' => $row->transaction_date,
                'chart_of_account_uid' => $row->resolved_coa_uid,
                'kode' => $coa?->kode,
                'nama' => $coa?->nama,
                'saldo_normal' => $coa?->saldo_normal,
                'debit' => (float) $row->debit,
                'credit' => (float) $row->credit,
                'reference_type' => $row->reference_type,
                'reference_uid' => $row->reference_uid,
                'description' => $row->description,
                'created_at' => $row->created_at,
                'source' => $row->source,
            ];
        });

        // ponytail: ordering is now done in SQL on the wrapped subquery (see $wrapped->orderBy above)
        // so pagination is deterministic and manual journals are no longer scattered onto later pages.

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

    /**
     * List unbalanced GL entries (balance_reference_uid IS NULL).
     * MULTISTORE: filter by store_uid from X-Store-UID header.
     */
    public function ledgerUnbalanced(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 50), 200);
        $allowedSort = ['created_at', 'transaction_date', 'debit', 'credit', 'description', 'reference_type', 'chart_of_account_uid'];
        $sortBy = $request->input('sort_by', 'created_at');
        $sortBy = in_array($sortBy, $allowedSort) ? $sortBy : 'created_at';
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $storeUid = StoreContext::uid();

        $rows = DB::table('general_ledger as gl')
            ->leftJoin('chart_of_accounts as coa', 'gl.chart_of_account_uid', '=', 'coa.uid')
            ->select(
                'gl.*',
                DB::raw("CONCAT('(',coa.kode,') ', coa.nama) as kode")
            )
            ->whereNull('gl.balance_reference_uid')
            ->where('gl.reference_type', '!=', 'opening_balance')
            ->when($storeUid, fn($q) => $q->where('gl.store_uid', $storeUid))
            ->orderBy($sortBy, $sortOrder)
            ->paginate($perPage);

        return response()->json([
            'data' => $rows->items(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ],
            'message' => 'Data dengan balance_reference_uid null berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
