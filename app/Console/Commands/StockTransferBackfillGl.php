<?php

namespace App\Console\Commands;

use App\Models\StockMovement;
use App\Models\StockTransferItem;
use App\Models\Store;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Illuminate\Console\Command;

class StockTransferBackfillGl extends Command
{
    protected $signature = 'stock-transfer:backfill-gl';

    protected $description = 'Backfill general_ledger entries for stock transfer movements (in-transit + loss)';

    public function handle(LedgerPostingService $ledger): int
    {
        $origMultistore = config('multistore.enabled', false);
        config(['multistore.enabled' => true]);
        $stores = Store::all()->keyBy('uid');

        // Pass 1: create missing transfer_loss movements for historical shortfalls that
        // were already return-validated. withoutEvents avoids posting GL with the wrong
        // store scope here — Pass 2 posts every transfer movement with the correct scope.
        $created = 0;
        StockTransferItem::whereNotNull('return_validated_at')
            ->whereColumn('kuantitas_diterima', '<', 'kuantitas')
            ->chunkById(500, function ($items) use (&$created) {
                foreach ($items as $item) {
                    $loss = (float) $item->kuantitas - (float) $item->kuantitas_diterima - (float) ($item->kuantitas_return ?? 0);
                    if ($loss <= 0) {
                        continue;
                    }
                    $transfer = $item->transfer;
                    if (!$transfer) {
                        continue;
                    }
                    $exists = StockMovement::where('referensi_uid', $transfer->uid)
                        ->where('product_uid', $item->product_uid)
                        ->where('tipe', 'transfer_loss')
                        ->exists();
                    if ($exists) {
                        continue;
                    }

                    StockMovement::withoutEvents(fn () => StockMovement::create([
                        'store_uid' => $transfer->store_uid_source,
                        'product_uid' => $item->product_uid,
                        'tipe' => 'transfer_loss',
                        'kuantitas' => -$loss,
                        'stok_sebelum' => $item->stok_sebelum_source ?: 0,
                        'stok_sesudah' => $item->stok_sebelum_source ?: 0,
                        'referensi_uid' => $transfer->uid,
                        'referensi_tipe' => 'stock_transfer',
                        'alasan' => "Loss selisih mutasi {$transfer->nomor_transfer}",
                        'user_uid' => null,
                    ]));
                    $created++;
                }
            });
        $this->info("Created {$created} missing transfer_loss movements.");

        // Pass 2: (re)post GL for every transfer movement — clear + insert + link is idempotent.
        $posted = 0;
        StockMovement::whereIn('tipe', ['transfer_out', 'transfer_in', 'transfer_loss'])
            ->chunkById(500, function ($rows) use ($ledger, $stores, &$posted) {
                foreach ($rows as $movement) {
                    $this->scopeToStore($movement->store_uid, $stores);
                    $ledger->post($movement);
                    $posted++;
                }
            });
        $this->info("Posted GL for {$posted} transfer movements.");

        config(['multistore.enabled' => $origMultistore]);
        app()->forgetInstance(StoreContext::class);

        return self::SUCCESS;
    }

    private function scopeToStore(?string $storeUid, $stores): void
    {
        if ($storeUid && isset($stores[$storeUid])) {
            app()->instance(StoreContext::class, new StoreContext($stores[$storeUid]));
        } else {
            app()->forgetInstance(StoreContext::class);
        }
    }
}
