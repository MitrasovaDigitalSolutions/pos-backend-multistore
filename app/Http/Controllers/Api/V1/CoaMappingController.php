<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TransactionCoaMapping;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;

class CoaMappingController extends Controller
{
    public function index()
    {
        $mappings = TransactionCoaMapping::with('coa')->get();

        $data = $mappings->map(function ($m) {
            return [
                'transaction_type' => $m->transaction_type,
                'slot' => $m->slot,
                'chart_of_account_uid' => $m->chart_of_account_uid,
                'kode' => $m->coa?->kode,
                'nama' => $m->coa?->nama,
            ];
        });

        return Response::json([
            'status' => 'success',
            'message' => 'Daftar pemetaan COA transaksi.',
            'data' => $data,
        ]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'mappings' => 'required|array',
            'mappings.*.transaction_type' => 'required|string',
            'mappings.*.slot' => 'required|string',
            'mappings.*.chart_of_account_uid' => 'required|string|exists:chart_of_accounts,uid',
        ]);

        DB::transaction(function () use ($request) {
            foreach ($request->input('mappings') as $item) {
                $mapping = TransactionCoaMapping::updateOrCreate(
                    [
                        'transaction_type' => $item['transaction_type'],
                        'slot' => $item['slot'],
                    ],
                    [
                        'chart_of_account_uid' => $item['chart_of_account_uid'],
                    ]
                );

                StoreContext::assertOwns($mapping);
            }
        });

        // ponytail: observer is a shared singleton; drop its caches so new
        // transactions use the updated mapping immediately (no worker restart).
        app(LedgerPostingService::class)->clearCaches();

        return Response::json([
            'status' => 'success',
            'message' => 'Pemetaan COA berhasil diperbarui.',
            'data' => null,
        ]);
    }
}
