<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Populasi pivot product_stores untuk produk master yang belum punya
 * pivot di store tertentu (mis. hasil import langsung ke DB).
 * Nilai pivot diambil dari kolom master produk.
 *
 * Idempotent: produk yang sudah punya pivot di store tsb dilewati.
 *
 * Usage:
 *   php artisan populate:item_stores                          # semua store aktif
 *   php artisan populate:item_stores --store=pusat-001        # store tertentu
 *   php artisan populate:item_stores --store=a --store=b      # beberapa store
 */
class PopulateItemStores extends Command
{
    protected $signature = 'populate:item_stores
        {--store=* : uid store yang mau dipopulasi (bisa diulang; default semua store aktif)}';

    protected $description = 'Isi pivot product_stores dari master produk untuk store yang dipilih';

    public function handle(): int
    {
        $stores = $this->option('store')
            ? Store::whereIn('uid', $this->option('store'))->get()
            : Store::where('is_active', true)->get();

        if ($stores->isEmpty()) {
            $this->error('Tidak ada store yang cocok.');
            return self::FAILURE;
        }

        $totalInserted = 0;

        foreach ($stores as $store) {
            $storeInserted = 0;

            // Bahan baku hanya di-pivot ke store pusat (is_central = true).
            // Toko cabang biasa hanya menerima barang jadi & jasa.
            $productQuery = Product::query()
                ->whereDoesntHave('productStores', fn ($q) => $q->withoutGlobalScope('store')->where('store_uid', $store->uid));

            if (! $store->is_central) {
                $productQuery->where('is_raw_material', false);
            }

            $productQuery
                ->select(['uid', 'stok', 'harga_beli', 'harga_jual', 'harga_beli_avg', 'margin', 'status'])
                ->chunkById(500, function ($products) use ($store, &$storeInserted) {
                    $now = now();
                    $rows = $products->map(fn (Product $p) => [
                        'product_uid' => $p->uid,
                        'store_uid' => $store->uid,
                        'stok' => $p->stok,
                        'harga_beli' => $p->harga_beli,
                        'harga_jual' => $p->harga_jual,
                        'harga_beli_avg' => $p->harga_beli_avg,
                        'margin' => $p->margin,
                        'status' => $p->status,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();

                    // ponytail: insertOrIgnore — race-safe & idempotent (unique product_uid+store_uid)
                    $storeInserted += ProductStore::withoutGlobalScope('store')->insertOrIgnore($rows);
                });

            $totalInserted += $storeInserted;
            $this->line("  {$store->nama}: +{$storeInserted} pivot.");
        }

        $this->info("Selesai: {$totalInserted} pivot dibuat.");
        return self::SUCCESS;
    }
}