<?php

namespace App\Observers;

use App\Models\Product;
use App\Models\Store;
use App\Models\ProductPriceLog;
use Illuminate\Support\Facades\Auth;

class ProductObserver
{
    /**
     * Handle the Product "updated" event.
     */
    public function updated(Product $product): void
    {
        // Check if price-related fields were changed
        if ($product->isDirty(['harga_beli', 'harga_jual', 'margin'])) {
            ProductPriceLog::create([
                'product_uid' => $product->uid,
                'user_uid' => Auth::id(), // Will be null if triggered from console/CLI seeder
                'harga_beli_lama' => (int) $product->getOriginal('harga_beli'),
                'harga_beli_baru' => (int) $product->harga_beli,
                'harga_jual_lama' => (int) $product->getOriginal('harga_jual'),
                'harga_jual_baru' => (int) $product->harga_jual,
                'margin_lama' => $product->getOriginal('margin') !== null ? (float) $product->getOriginal('margin') : null,
                'margin_baru' => $product->margin !== null ? (float) $product->margin : null,
                'sumber' => $product->price_log_sumber ?? 'manual',
                'referensi_uid' => $product->price_log_referensi_uid ?? null,
                'catatan' => $product->price_log_catatan ?? null,
            ]);
        }
    }

    /**
     * Distribute a newly created product to every active store (branch),
     * seeded from the master product's prices. Runs for all creation paths
     * (controller single/bulk, Excel import, seeders).
     */
    public function created(Product $product): void
    {
        if (!\App\Support\StoreContext::enabled()) {
            return;
        }

        // Bahan baku (raw material) hanya di-pivot ke toko pusat/gudang pusat.
        // Toko cabang biasa hanya menerima barang jadi & jasa.
        $storesQuery = \App\Models\Store::where('is_active', true);
        if ($product->is_raw_material) {
            $storesQuery->where('is_central', true);
        }
        $storeUids = $storesQuery->pluck('uid');

        foreach ($storeUids as $storeUid) {
            // ponytail: bypass BelongsToStore global scope — filter by store_uid
            // explicitly so rows for OTHER stores are not hidden by the scope.
            $product->productStores()->withoutGlobalScope('store')->firstOrCreate(
                ['store_uid' => $storeUid],
                [
                    'stok' => 0,
                    'harga_beli' => $product->harga_beli ?? 0,
                    'harga_jual' => $product->harga_jual ?? 0,
                    'harga_beli_avg' => $product->harga_beli_avg,
                    'margin' => $product->margin ?? 0,
                    'harga_grosir' => $product->harga_grosir,
                    'min_qty_grosir' => $product->min_qty_grosir,
                    'is_grosir' => $product->is_grosir ?? false,
                    'status' => 'active',
                ]
            );
        }
    }
}
