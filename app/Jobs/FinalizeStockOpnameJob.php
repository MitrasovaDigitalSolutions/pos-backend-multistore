<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class FinalizeStockOpnameJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $stockOpnameId;
    protected string $userId;
    protected ?string $storeId;

    /**
     * Create a new job instance.
     */
    public function __construct(string $stockOpnameId, string $userId, ?string $storeId = null)
    {
        $this->stockOpnameId = $stockOpnameId;
        $this->userId = $userId;
        $this->storeId = $storeId;
        $this->queue = 'stockOpname';
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $opname = StockOpname::find($this->stockOpnameId);

        if (!$opname) {
            return;
        }

        // Lock for update to ensure status doesn't change
        $opname = StockOpname::where('uid', $opname->uid)->lockForUpdate()->first();

        if ($opname->status !== 'processing') {
            return;
        }

        try {
            DB::transaction(function () use ($opname) {
                $items = $opname->items;
                $total = count($items);

                // Update total items count in db
                $opname->update([
                    'total_items' => $total,
                    'processed_items' => 0,
                    'progress' => 0,
                ]);

                foreach ($items as $index => $item) {
                    $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();

                    if ($product && !$product->is_jasa) {
                        $stokSistem = $product->stok;
                        $stokFisik = $item->stok_fisik;
                        $selisih = $stokFisik - $stokSistem;

                        // Update item values based on locked system stock
                        $item->update([
                            'stok_sistem' => $stokSistem,
                            'selisih' => $selisih,
                        ]);

                        // Update product stock and log movement if there is difference
                        if ($selisih !== 0) {
                            $product->stok = $stokFisik;
                            $product->save();

                            StockMovement::create([
                                'store_uid' => $this->storeId,
                                'product_uid' => $product->uid,
                                'tipe' => 'opname',
                                'kuantitas' => $selisih,
                                'stok_sebelum' => $stokSistem,
                                'stok_sesudah' => $stokFisik,
                                'referensi_uid' => $opname->uid,
                                'referensi_tipe' => 'opname',
                                'alasan' => $item->alasan ?? 'Penyesuaian hasil stock opname',
                                'user_uid' => $this->userId,
                            ]);
                        }
                    }

                    $processed = $index + 1;
                    $progress = (int) (($processed / $total) * 100);

                    $opname->update([
                        'processed_items' => $processed,
                        'progress' => $progress,
                    ]);
                }

                $opname->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'progress' => 100,
                ]);
            });

            ActivityLog::log(
                'finalize_opname',
                "Stock opname '{$opname->nomor_opname}' was finalized.",
                $opname,
                ['new' => $opname->toArray()]
            );

        } catch (\Throwable $e) {
            // Rollback happened, update status to failed
            $opname->update([
                'status' => 'failed',
                'error_message' => $e->getMessage() . PHP_EOL . $e->getTraceAsString(),
            ]);
        }
    }
}
