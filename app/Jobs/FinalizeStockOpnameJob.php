<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class FinalizeStockOpnameJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $stockOpnameId;
    protected string $userId;
    protected ?string $storeId;

    // Write progress to DB every N items to reduce I/O overhead.
    private const PROGRESS_BATCH_SIZE = 10;

    /**
     * Create a new job instance.
     */
    public function __construct(string $stockOpnameId, string $userId, ?string $storeId = null)
    {
        $this->stockOpnameId = $stockOpnameId;
        $this->userId        = $userId;
        $this->storeId       = $storeId;
        $this->queue         = 'stockOpname';
    }

    /**
     * Execute the job.
     *
     * Two-phase strategy
     * ──────────────────
     * Phase 1  (outside any transaction)
     *   Read each item's current system stock, calculate the difference, and write
     *   that metadata back to the opname item row.  Progress updates are committed
     *   after every PROGRESS_BATCH_SIZE items so the polling endpoint sees live
     *   progress without waiting for a long-running transaction to commit.
     *
     * Phase 2  (single atomic transaction)
     *   Re-lock every product that needs adjustment, apply the stock changes, and
     *   create the corresponding stock-movement records.  Because this is one
     *   transaction, any failure rolls back ALL stock changes — preserving the
     *   all-or-nothing guarantee the application relies on.
     *
     * On failure the catch block resets processed_items and progress to 0 so the
     * polling endpoint reflects the failed state correctly.
     */
    public function handle(): void
    {
        // Authenticate the user so observers (like ProductObserver) capture the correct user_uid
        $user = User::find($this->userId);
        if ($user) {
            Auth::setUser($user);
        }

        $opname = StockOpname::find($this->stockOpnameId);

        if (!$opname) {
            return;
        }

        // Lock to prevent concurrent finalize attempts
        $opname = StockOpname::where('uid', $opname->uid)->lockForUpdate()->first();

        if ($opname->status !== 'processing') {
            return;
        }

        try {
            $items = $opname->items;
            $total = count($items);

            // Initialise counters — committed immediately, visible to the polling endpoint
            $opname->update([
                'total_items'     => $total,
                'processed_items' => 0,
                'progress'        => 0,
            ]);

            // ── Phase 1: pre-compute (no stock writes) ────────────────────────────
            // Collect items that require a stock adjustment so Phase 2 only touches
            // products with an actual difference.
            $pendingChanges = [];

            $productUids = $items->pluck('product_uid')->unique()->toArray();
            $products = Product::whereIn('uid', $productUids)->get()->keyBy('uid');

            foreach ($items as $index => $item) {
                $product = $products->get($item->product_uid);

                if ($product && !$product->is_jasa) {
                    $stokSistem = (float) $product->stockPriceRecord($this->storeId)->stok;
                    $stokFisik  = $item->stok_fisik;
                    $selisih    = $stokFisik - $stokSistem;

                    // Persist metadata on the opname item (not a stock change)
                    $item->update([
                        'stok_sistem' => $stokSistem,
                        'selisih'     => $selisih,
                    ]);

                    // Queue for Phase 2 when stock differs or brand/category needs update
                    if ($selisih !== 0 || !empty($item->brand_uid) || !empty($item->category_uid)) {
                        $pendingChanges[] = [
                            'item'         => $item,
                            'product_uid'  => $product->uid,
                            'stok_fisik'   => $stokFisik,
                            'stok_sistem'  => $stokSistem, // snapshot — used to detect races
                        ];
                    }
                }

                // Throttled progress write — visible to other connections immediately
                $processed = $index + 1;
                if ($processed % self::PROGRESS_BATCH_SIZE === 0 || $processed === $total) {
                    $opname->update([
                        'processed_items' => $processed,
                        'progress'        => (int) (($processed / $total) * 100),
                    ]);
                }
            }

            // ── Phase 2: apply stock changes atomically ───────────────────────────
            DB::transaction(function () use ($opname, $pendingChanges) {
                foreach ($pendingChanges as $change) {
                    // Re-lock the product at application time to guard against races
                    // between Phase 1 and Phase 2.
                    $product = Product::where('uid', $change['product_uid'])->lockForUpdate()->first();

                    if (!$product) {
                        continue;
                    }

                    $stokSistem = (float) $product->stockPriceRecord($this->storeId)->stok; // authoritative value under lock
                    $stokFisik  = $change['stok_fisik'];
                    $selisih    = $stokFisik - $stokSistem;

                    // If stock changed between phases, update the metadata we stored earlier
                    if ($stokSistem !== $change['stok_sistem']) {
                        $change['item']->update([
                            'stok_sistem' => $stokSistem,
                            'selisih'     => $selisih,
                        ]);
                    }

                    $shouldSave = false;

                    if (!empty($change['item']->brand_uid) && $product->brand_uid !== $change['item']->brand_uid) {
                        $product->brand_uid = $change['item']->brand_uid;
                        $shouldSave = true;
                    }

                    if (!empty($change['item']->category_uid) && $product->category_uid !== $change['item']->category_uid) {
                        $product->category_uid = $change['item']->category_uid;
                        $shouldSave = true;
                    }

                    if ($shouldSave) {
                        $product->save();
                    }

                    if ($selisih !== 0) {
                        $rec = $product->stockPriceRecord($this->storeId);
                        $rec->stok = $stokFisik;
                        $rec->save();

                        StockMovement::create([
                            'store_uid'      => $this->storeId,
                            'product_uid'    => $product->uid,
                            'tipe'           => 'opname',
                            'kuantitas'      => $selisih,
                            'stok_sebelum'   => $stokSistem,
                            'stok_sesudah'   => $stokFisik,
                            'referensi_uid'  => $opname->uid,
                            'referensi_tipe' => 'opname',
                            'alasan'         => $change['item']->alasan ?? 'Penyesuaian hasil stock opname',
                            'user_uid'       => $this->userId,
                        ]);
                    }
                }

                $opname->update([
                    'status'       => 'completed',
                    'completed_at' => now(),
                    'progress'     => 100,
                ]);
            });

            ActivityLog::log(
                'finalize_opname',
                "Stock opname '{$opname->nomor_opname}' was finalized.",
                $opname,
                ['new' => $opname->toArray()]
            );

        } catch (\Throwable $e) {
            // Phase 2 rolled back — reset progress counters so the polling endpoint
            // reflects the failed state (not a partial progress value from Phase 1).
            $opname->update([
                'status'          => 'failed',
                'processed_items' => 0,
                'progress'        => 0,
                'error_message'   => $e->getMessage() . PHP_EOL . $e->getTraceAsString(),
            ]);
        }
    }
}
