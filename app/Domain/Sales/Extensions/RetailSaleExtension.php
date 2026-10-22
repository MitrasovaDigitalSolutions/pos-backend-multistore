<?php

namespace App\Domain\Sales\Extensions;

use App\Domain\Sales\Contracts\SaleExtension;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class RetailSaleExtension implements SaleExtension
{
    /**
     * Validate that stock is sufficient for all items in the sale transaction.
     */
    public function validateStock(Sale $sale): void
    {
        if ($sale->items()->count() === 0) {
            throw ValidationException::withMessages([
                'items' => ['Transaksi tidak memiliki item.'],
            ]);
        }

        $storeUid = $sale->store_uid;
        $productUids = $sale->items->pluck('product_uid')->unique()->all();

        $products = Product::with('productStores')
            ->whereIn('uid', $productUids)
            ->get()
            ->keyBy('uid');

        foreach ($sale->items as $item) {
            $product = $products->get($item->product_uid);

            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => ["Produk {$item->nama_produk} tidak ditemukan."],
                ]);
            }

            if ($product->is_jasa) {
                continue;
            }

            $rec = $product->stockPriceRecord($storeUid);
            $stokSebelum = (float) $rec->stok;

            if ($stokSebelum < $item->kuantitas) {
                throw ValidationException::withMessages([
                    'items' => ["Stok {$product->nama} tidak mencukupi. Sisa stok: {$stokSebelum}."],
                ]);
            }
        }
    }

    /**
     * Deduct inventory stock for sale items and log movement.
     */
    public function deductStock(Sale $sale, User $cashier): void
    {
        if ($sale->items()->count() === 0) {
            throw ValidationException::withMessages([
                'items' => ['Transaksi tidak memiliki item.'],
            ]);
        }

        $storeUid = $sale->store_uid;
        $productUids = $sale->items->pluck('product_uid')->unique()->all();

        $products = Product::with('productStores')
            ->whereIn('uid', $productUids)
            ->lockForUpdate()
            ->get()
            ->keyBy('uid');

        foreach ($sale->items as $item) {
            $product = $products->get($item->product_uid);

            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => ["Produk {$item->nama_produk} tidak ditemukan."],
                ]);
            }

            if ($product->is_jasa) {
                continue;
            }

            $rec = $product->stockPriceRecord($storeUid);
            $stokSebelum = (float) $rec->stok;

            if ($stokSebelum < $item->kuantitas) {
                throw ValidationException::withMessages([
                    'items' => ["Stok {$product->nama} tidak mencukupi. Sisa stok: {$stokSebelum}."],
                ]);
            }

            $stokSesudah = $stokSebelum - $item->kuantitas;

            $rec->stok = $stokSesudah;
            $rec->save();

            StockMovement::create([
                'store_uid' => $storeUid,
                'product_uid' => $product->uid,
                'tipe' => 'sale',
                'kuantitas' => -$item->kuantitas,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'referensi_uid' => $sale->uid,
                'referensi_tipe' => 'sale',
                'alasan' => 'Transaksi penjualan '.$sale->nomor_transaksi,
                'user_uid' => $cashier->uid,
            ]);
        }
    }

    /**
     * Optional domain hook executed after transaction record and payment are saved.
     */
    public function afterSaleCompleted(Sale $sale, array $payload): void
    {
        // No-op for retail. Subclasses may override.
    }
}
