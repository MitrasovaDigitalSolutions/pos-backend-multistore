<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunLedgerBackfill;
use App\Services\LedgerPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\ValidationException;

class LedgerController extends Controller
{
    public function __construct(
        protected LedgerPostingService $ledgerPostingService,
    ) {}

    // ponytail: admin-triggered rebuild of general_ledger from source transactions.
    // Dispatched to the queue so the UI never blocks on the (slow) backfill; progress is
    // polled via backfillStatus(). Operational rows resolve their CoA from the current
    // mapping, so this is only needed to attach mapping refs to historical rows.
    public function backfill(Request $request)
    {
        $current = Cache::get('ledger:backfill:status');
        if (isset($current['status']) && in_array($current['status'], ['queued', 'running'], true)) {
            return Response::json([
                'status' => 'error',
                'message' => 'Backfill sedang berjalan.',
                'data' => $current,
            ], 409);
        }

        Cache::put('ledger:backfill:status', [
            'status' => 'queued',
            'queued_at' => now()->toDateTimeString(),
        ], now()->addHours(2));

        RunLedgerBackfill::dispatch();

        return Response::json([
            'status' => 'success',
            'message' => 'Backfill dimulai di background.',
            'data' => ['status' => 'queued'],
        ], 202);
    }

    public function backfillStatus()
    {
        return Response::json([
            'status' => 'success',
            'data' => Cache::get('ledger:backfill:status', ['status' => 'idle']),
        ]);
    }

    public function balanceEntry(Request $request): JsonResponse
    {
        $request->validate([
            'unbalanced_uid' => 'required_without:entries|string|exists:general_ledger,uid',
            'chart_of_account_uid' => 'required_without_all:entries,allocations|string|exists:chart_of_accounts,uid',
            'allocations' => 'required_without_all:entries,chart_of_account_uid|array|min:1',
            'allocations.*.chart_of_account_uid' => 'required|string|exists:chart_of_accounts,uid',
            'allocations.*.amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'entries' => 'sometimes|required|array|min:1',
            'entries.*.unbalanced_uid' => 'required|string|exists:general_ledger,uid',
            'entries.*.chart_of_account_uid' => 'required_without:entries.*.allocations|string|exists:chart_of_accounts,uid',
            'entries.*.allocations' => 'required_without:entries.*.chart_of_account_uid|array|min:1',
            'entries.*.allocations.*.chart_of_account_uid' => 'required|string|exists:chart_of_accounts,uid',
            'entries.*.allocations.*.amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);

        if ($request->has('entries') && ($request->has('unbalanced_uid') || $request->has('chart_of_account_uid') || $request->has('allocations'))
            || $request->has('allocations') && $request->has('chart_of_account_uid')) {
            throw ValidationException::withMessages(['payload' => 'Format flat, entries, dan allocations tidak boleh dicampur.']);
        }

        $entries = $request->input('entries') ?? [[
            'unbalanced_uid' => $request->input('unbalanced_uid'),
            'allocations' => $request->input('allocations') ?? [[
                'chart_of_account_uid' => $request->input('chart_of_account_uid'),
            ]],
        ]];

        try {
            $results = DB::transaction(fn () => array_map(
                fn ($entry) => $this->ledgerPostingService->balanceEntry(
                    $entry['unbalanced_uid'],
                    $entry['allocations'] ?? [['chart_of_account_uid' => $entry['chart_of_account_uid']]],
                ),
                $entries
            ));
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Entry balancing berhasil dibuat.',
            'data' => $results,
        ], 201);
    }
}
