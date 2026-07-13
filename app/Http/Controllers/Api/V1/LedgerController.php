<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunLedgerBackfill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Response;

class LedgerController extends Controller
{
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
}
