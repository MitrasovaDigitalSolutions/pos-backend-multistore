<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class FinalizeStockOpnameJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $stockOpnameId;
    protected string $userId;
    protected ?string $storeId;

    // Batch chunk size for processing and DB operations
    private const CHUNK_SIZE = 500;
    // Write progress to DB every N items to reduce I/O overhead.
    private const PROGRESS_BATCH_SIZE = 100;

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
            $total = $opname->items()->count();

            // Initialise counters — committed immediately, visible to the polling endpoint
            $opname->update([
                'total_items'     => $total,
                'processed_items' => 0,
                'progress'        => 0,
            ]);

            // ── Phase 1: pre-compute (chunked) ───────────────────────────────────
            $processed = 0;
            $pendingChanges = [];

            $opname->items()->chunkById(self::CHUNK_SIZE, function ($itemsChunk) use ($opname, $total, &$processed, &$pendingChanges) {
                $productUids = $itemsChunk->pluck('product_uid')->unique()->toArray();
                $products = Product::whereIn('uid', $productUids)->get()->keyBy('uid');

                foreach ($itemsChunk as $item) {
                    $product = $products->get($item->product_uid);

                    if ($product && !$product->is_jasa) {
                        $stokSistem = (float) $product->stockPriceRecord($this->storeId)->stok;
                        $stokFisik  = (float) $item->stok_fisik;
                        $selisih    = $stokFisik - $stokSistem;

                        // Persist metadata on the opname item
                        $item->update([
                            'stok_sistem' => $stokSistem,
                            'selisih'     => $selisih,
                        ]);

                        // Queue for Phase 2 when stock differs or brand/category needs update
                        if ($selisih != 0 || !empty($item->brand_uid) || !empty($item->category_uid)) {
                            $pendingChanges[] = [
                                'item_uid'     => $item->uid,
                                'product_uid'  => $product->uid,
                                'brand_uid'    => $item->brand_uid,
                                'category_uid' => $item->category_uid,
                                'alasan'       => $item->alasan,
                                'stok_fisik'   => $stokFisik,
                                'stok_sistem'  => $stokSistem, // snapshot to detect races
                            ];
                        }
                    }

                    $processed++;
                    if ($processed % self::PROGRESS_BATCH_SIZE === 0 || $processed === $total) {
                        // Phase 1 occupies 0% - 60% of visible progress
                        $opname->update([
                            'processed_items' => $processed,
                            'progress'        => $total > 0 ? (int) (($processed / $total) * 60) : 60,
                        ]);
                    }
                }
            });

            // ── Phase 2: apply stock changes atomically in batches ────────────────
            DB::transaction(function () use ($opname, $pendingChanges, $total) {
                $changeChunks = array_chunk($pendingChanges, self::CHUNK_SIZE);
                $totalChanges = count($pendingChanges);
                $appliedCount = 0;

                foreach ($changeChunks as $batch) {
                    $productUids = array_column($batch, 'product_uid');
                    
                    // Lock only the products in this batch
                    $products = Product::whereIn('uid', $productUids)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('uid');

                    $itemUids = array_column($batch, 'item_uid');
                    $items = StockOpnameItem::whereIn('uid', $itemUids)
                        ->get()
                        ->keyBy('uid');

                    foreach ($batch as $change) {
                        $product = $products->get($change['product_uid']);
                        $item = $items->get($change['item_uid']);

                        if (!$product || !$item) {
                            continue;
                        }

                        $stokSistem = (float) $product->stockPriceRecord($this->storeId)->stok;
                        $stokFisik  = (float) $change['stok_fisik'];
                        $selisih    = $stokFisik - $stokSistem;

                        // If stock changed between Phase 1 and Phase 2 lock
                        if ($stokSistem !== (float) $change['stok_sistem']) {
                            $item->update([
                                'stok_sistem' => $stokSistem,
                                'selisih'     => $selisih,
                            ]);
                        }

                        $shouldSave = false;

                        if (!empty($change['brand_uid']) && $product->brand_uid !== $change['brand_uid']) {
                            $product->brand_uid = $change['brand_uid'];
                            $shouldSave = true;
                        }

                        if (!empty($change['category_uid']) && $product->category_uid !== $change['category_uid']) {
                            $product->category_uid = $change['category_uid'];
                            $shouldSave = true;
                        }

                        if ($selisih != 0) {
                            $rec = $product->stockPriceRecord($this->storeId);
                            $rec->stok = $stokFisik;
                            $rec->save();

                            $movement = new StockMovement([
                                'store_uid'      => $this->storeId,
                                'product_uid'    => $product->uid,
                                'tipe'           => 'opname',
                                'kuantitas'      => $selisih,
                                'stok_sebelum'   => $stokSistem,
                                'stok_sesudah'   => $stokFisik,
                                'referensi_uid'  => $opname->uid,
                                'referensi_tipe' => 'opname',
                                'alasan'         => $change['alasan'] ?? 'Penyesuaian hasil stock opname',
                                'user_uid'       => $this->userId,
                            ]);
                            $movement->save();
                        }

                        if ($shouldSave) {
                            $product->save();
                        }

                        $appliedCount++;
                    }

                    if ($totalChanges > 0) {
                        // Phase 2 occupies 60% - 99% of visible progress
                        $p2Progress = 60 + (int) (($appliedCount / $totalChanges) * 39);
                        $opname->update([
                            'progress' => min(99, $p2Progress),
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
