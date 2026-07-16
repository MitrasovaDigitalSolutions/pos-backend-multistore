<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ManualJournalRequest;
use App\Models\ManualJournal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManualJournalController extends Controller
{
    public function index()
    {
        $journals = ManualJournal::with('creator')->latest('transaction_date')->latest('created_at')->paginate(15);
        return $this->responsePaginated($journals);
    }

    public function store(ManualJournalRequest $request)
    {
        $validated = $request->validated();
        $validated['created_by'] = auth('sanctum')->user()->uid ?? null;

        try {
            DB::beginTransaction();

            // ponytail: use the casted date (date-only) so the reference is MJ-20260713-0001, not MJ-...T08:45...Z-0001
            $txDate = \Carbon\Carbon::parse($validated['transaction_date'])->toDateString();
            // ponytail: store a real datetime (date + current time) so same-day manual journals
            // sort deterministically in the ledger; the date part above still drives the reference number.
            $validated['transaction_date'] = \Carbon\Carbon::parse($validated['transaction_date'])->setTimeFrom(now());
            $dateStr = str_replace('-', '', $txDate);
            $count = ManualJournal::withoutGlobalScopes()->whereDate('transaction_date', $txDate)->count() + 1;
            $validated['reference_number'] = 'MJ-' . $dateStr . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
            
            $journal = ManualJournal::create($validated);

            $journal->lines()->createMany($validated['lines']);

            DB::commit();

            return response()->json($journal->load('lines', 'lines.account'), 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to create manual journal: ' . $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        $journal = ManualJournal::with(['lines.account', 'creator'])->findOrFail($id);
        return response()->json($journal);
    }

    public function update(ManualJournalRequest $request, $id)
    {
        $journal = ManualJournal::findOrFail($id);
        
        if ($journal->status === 'voided') {
             return response()->json(['error' => 'Cannot update voided journal.'], 400);
        }
        
        if ($journal->status === 'posted' && $request->input('status') !== 'posted') {
            return response()->json(['error' => 'Cannot change status of posted journal unless voiding (use destroy endpoint for voiding).'], 400);
        }

        $validated = $request->validated();

        try {
            DB::beginTransaction();

            $journal->update([
                'transaction_date' => \Carbon\Carbon::parse($validated['transaction_date'])->setTimeFrom(now()),
                'description' => $validated['description'],
                'status' => $validated['status'],
            ]);

            $journal->lines()->delete();
            $journal->lines()->createMany($validated['lines']);

            DB::commit();

            return response()->json($journal->load('lines', 'lines.account'));
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to update manual journal: ' . $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        $journal = ManualJournal::findOrFail($id);
        
        if ($journal->status === 'voided') {
            return response()->json(['error' => 'Journal is already voided.'], 400);
        }

        try {
            DB::beginTransaction();
            
            $journal->update(['status' => 'voided']);
            
            // Should also reverse ledger entries if posted? 
            // In typical systems, "posted" triggers actual GL entries. 
            // For now simply changing status based on requirements.
            
            DB::commit();
            return response()->json(['message' => 'Manual journal voided successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to void manual journal: ' . $e->getMessage()], 500);
        }
    }
}
