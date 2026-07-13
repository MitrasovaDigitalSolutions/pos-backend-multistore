<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Response;

class LedgerController extends Controller
{
    // ponytail: admin-triggered rebuild of general_ledger from source transactions.
    // Operational rows resolve their CoA from the current mapping, so this is only needed
    // for the initial population (mapping changes auto-adjust reads without a backfill).
    public function backfill(Request $request)
    {
        Artisan::call('ledger:backfill');

        return Response::json([
            'status' => 'success',
            'message' => 'General ledger berhasil di-backfill ulang.',
            'data' => ['output' => Artisan::output()],
        ]);
    }
}
