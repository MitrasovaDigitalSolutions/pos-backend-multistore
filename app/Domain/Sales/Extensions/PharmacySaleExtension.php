<?php

namespace App\Domain\Sales\Extensions;

use App\Models\Prescription;
use App\Models\PrescriptionIngredient;
use App\Models\PrescriptionHistory;
use App\Models\PrescriptionHistoryIngredient;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Validation\ValidationException;

/**
 * Pharmacy sale extension.
 * FEFO batch allocation, prescription racikan handling, and stock validation.
 */
class PharmacySaleExtension extends RetailSaleExtension
{
    /**
     * Validate that stock is sufficient for all items in the sale transaction,
     * including batch availability for products tracked by batches.
     */
    public function validateStock(Sale $sale): void
    {
        $hasItems = $sale->items()->count() > 0;
        $prescriptions = $sale->prescriptions_payload 
            ?? request()->input('prescriptions') 
            ?? request()->input('compounded_items', []);
        $hasPrescriptions = is_array($prescriptions) && ! empty($prescriptions);

        if (! $hasItems && ! $hasPrescriptions) {
            throw ValidationException::withMessages([
                'items' => ['Transaksi tidak memiliki item atau racikan.'],
            ]);
        }

        if ($hasItems) {
            parent::validateStock($sale);
        }

        $storeUid = $sale->store_uid;

        foreach ($sale->items as $item) {
            $hasBatches = ProductBatch::where('store_uid', $storeUid)
                ->where('product_uid', $item->product_uid)
                ->exists();

            if (! $hasBatches) {
                continue;
            }

            $availableStock = (float) ProductBatch::where('store_uid', $storeUid)
                ->where('product_uid', $item->product_uid)
                ->active()
                ->sum('current_stock');

            if ($availableStock < (float) $item->kuantitas) {
                throw ValidationException::withMessages([
                    'items' => ["Stok batch untuk produk {$item->nama_produk} tidak mencukupi. Sisa stok batch aktif: {$availableStock}."],
                ]);
            }
        }

        // Prescriptions / Racikan ingredients stock validation
        $prescriptions = $sale->prescriptions_payload 
            ?? request()->input('prescriptions') 
            ?? request()->input('compounded_items', []);
        if (is_array($prescriptions) && ! empty($prescriptions)) {
            $requiredIngredients = [];
            foreach ($prescriptions as $racikan) {
                foreach ($racikan['ingredients'] ?? [] as $ing) {
                    $pUid = $ing['product_uid'];
                    $qty = (float) $ing['kuantitas'];
                    $requiredIngredients[$pUid] = ($requiredIngredients[$pUid] ?? 0) + $qty;
                }
            }

            foreach ($requiredIngredients as $productUid => $requiredQty) {
                $product = Product::with('productStores')->find($productUid);
                if (! $product) {
                    throw ValidationException::withMessages([
                        'prescriptions' => ["Bahan produk tidak ditemukan: {$productUid}"],
                    ]);
                }

                $rec = $product->storeRecord($storeUid) ?? $product->stockPriceRecord($storeUid);
                $availableProductStock = (float) ($rec?->stok ?? 0);
                if ($availableProductStock < $requiredQty) {
                    throw ValidationException::withMessages([
                        'prescriptions' => ["Stok bahan {$product->nama} tidak mencukupi. Dibutuhkan: {$requiredQty}, tersedia: {$availableProductStock}."],
                    ]);
                }

                $hasBatches = ProductBatch::where('store_uid', $storeUid)
                    ->where('product_uid', $productUid)
                    ->exists();

                if ($hasBatches) {
                    $activeBatchStock = (float) ProductBatch::where('store_uid', $storeUid)
                        ->where('product_uid', $productUid)
                        ->active()
                        ->sum('current_stock');

                    if ($activeBatchStock < $requiredQty) {
                        throw ValidationException::withMessages([
                            'prescriptions' => ["Stok batch bahan {$product->nama} tidak mencukupi. Sisa stok batch aktif: {$activeBatchStock}."],
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Deduct inventory stock for sale items using FEFO allocation for batch-tracked items.
     */
    public function deductStock(Sale $sale, User $cashier): void
    {
        $this->validateStock($sale);

        $storeUid = $sale->store_uid;

        foreach ($sale->items as $item) {
            $hasBatches = ProductBatch::where('store_uid', $storeUid)
                ->where('product_uid', $item->product_uid)
                ->exists();

            if ($hasBatches) {
                $batches = ProductBatch::where('store_uid', $storeUid)
                    ->where('product_uid', $item->product_uid)
                    ->active()
                    ->fefo()
                    ->lockForUpdate()
                    ->get();

                $remainingQtyToDeduct = (float) $item->kuantitas;

                foreach ($batches as $batch) {
                    if ($remainingQtyToDeduct <= 0) {
                        break;
                    }

                    $deductQty = min($remainingQtyToDeduct, (float) $batch->current_stock);
                    $batch->current_stock -= $deductQty;

                    if ($batch->current_stock <= 0) {
                        $batch->status = 'depleted';
                    }
                    $batch->save();

                    SaleItemBatch::create([
                        'sale_item_uid' => $item->uid,
                        'product_batch_uid' => $batch->uid,
                        'quantity' => $deductQty,
                    ]);

                    $remainingQtyToDeduct -= $deductQty;
                }
            }
        }

        // Deduct stock for racikan ingredients
        $prescriptions = $sale->prescriptions_payload 
            ?? request()->input('prescriptions') 
            ?? request()->input('compounded_items', []);
        if (is_array($prescriptions) && ! empty($prescriptions)) {
            $firstSaleItemUid = $sale->items->first()?->uid;

            foreach ($prescriptions as $racikan) {
                $racikanName = $racikan['nama_racikan'] ?? 'Racikan';

                foreach ($racikan['ingredients'] ?? [] as $ing) {
                    $productUid = $ing['product_uid'];
                    $qtyToDeduct = (float) $ing['kuantitas'];

                    $product = Product::with('productStores')->find($productUid);
                    if (! $product) {
                        continue;
                    }

                    $rec = $product->storeRecord($storeUid) ?? $product->stockPriceRecord($storeUid);
                    $stokSebelum = (float) ($rec?->stok ?? 0);
                    $stokSesudah = $stokSebelum - $qtyToDeduct;

                    if ($rec) {
                        $rec->stok = $stokSesudah;
                        $rec->save();
                    }

                    StockMovement::create([
                        'store_uid' => $storeUid,
                        'product_uid' => $product->uid,
                        'tipe' => 'sale',
                        'kuantitas' => -$qtyToDeduct,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $sale->uid,
                        'referensi_tipe' => 'sale',
                        'alasan' => "Bahan racikan {$racikanName}",
                        'user_uid' => $cashier->uid,
                    ]);

                    $hasBatches = ProductBatch::where('store_uid', $storeUid)
                        ->where('product_uid', $productUid)
                        ->exists();

                    if ($hasBatches) {
                        $batches = ProductBatch::where('store_uid', $storeUid)
                            ->where('product_uid', $productUid)
                            ->active()
                            ->fefo()
                            ->lockForUpdate()
                            ->get();

                        $remainingBatchQty = $qtyToDeduct;
                        foreach ($batches as $batch) {
                            if ($remainingBatchQty <= 0) {
                                break;
                            }

                            $deductBatchQty = min($remainingBatchQty, (float) $batch->current_stock);
                            $batch->current_stock -= $deductBatchQty;

                            if ($batch->current_stock <= 0) {
                                $batch->status = 'depleted';
                            }
                            $batch->save();

                            SaleItemBatch::create([
                                'sale_item_uid' => $firstSaleItemUid,
                                'product_batch_uid' => $batch->uid,
                                'quantity' => $deductBatchQty,
                            ]);

                            $remainingBatchQty -= $deductBatchQty;
                        }
                    }
                }
            }
        }

        if ($sale->items()->count() > 0) {
            parent::deductStock($sale, $cashier);
        }
    }

    /**
     * Domain hook executed after transaction record and payment are saved.
     */
    public function afterSaleCompleted(Sale $sale, array $payload): void
    {
        $saleStoreUid = $sale->store_uid
            ?? (StoreContext::enabled() && StoreContext::uid() ? StoreContext::uid() : null)
            ?? ($sale->user?->store_uid);

        $prescriptions = $payload['prescriptions'] 
            ?? $payload['compounded_items'] 
            ?? $sale->prescriptions_payload 
            ?? [];
        if (! empty($prescriptions)) {
            foreach ($prescriptions as $racikan) {
                $rawPrescriptionUid = $racikan['prescription_uid'] ?? $racikan['uid'] ?? null;
                $prescriptionUid = ($rawPrescriptionUid && Prescription::where('uid', $rawPrescriptionUid)->exists())
                    ? $rawPrescriptionUid
                    : null;

                // If save_as_template is requested or no template exists and save_as_template is true
                if (! empty($racikan['save_as_template'])) {
                    $template = Prescription::create([
                        'store_uid' => $saleStoreUid,
                        'nama_racikan' => $racikan['nama_racikan'],
                        'jenis_racikan' => $racikan['jenis_racikan'] ?? 'puyer',
                        'aturan_pakai' => $racikan['aturan_pakai'] ?? null,
                        'tuslah_fee' => (float) ($racikan['tuslah_fee'] ?? 0),
                        'embalase_fee' => (float) ($racikan['embalase_fee'] ?? 0),
                    ]);

                    foreach ($racikan['ingredients'] ?? [] as $ing) {
                        $prod = Product::find($ing['product_uid']);
                        PrescriptionIngredient::create([
                            'prescription_uid' => $template->uid,
                            'product_uid' => $ing['product_uid'],
                            'nama_produk' => $ing['nama_produk'] ?? $prod?->nama ?? 'Unknown',
                            'kuantitas' => (float) $ing['kuantitas'],
                            'dosis' => $ing['dosis'] ?? $ing['dosis_per_kemasan'] ?? null,
                        ]);
                    }

                    if (! $prescriptionUid) {
                        $prescriptionUid = $template->uid;
                    }
                }

                $totalHarga = (float) ($racikan['total_harga'] ?? 0);
                if ($totalHarga <= 0 && isset($racikan['ingredients'])) {
                    $ingSubtotal = collect($racikan['ingredients'])->sum(function ($ing) {
                        return (float) ($ing['subtotal'] ?? ((float) ($ing['harga_satuan'] ?? 0) * (float) ($ing['kuantitas'] ?? 0)));
                    });
                    $tuslah = (float) ($racikan['tuslah_fee'] ?? 0);
                    $embalase = (float) ($racikan['embalase_fee'] ?? 0);
                    $totalHarga = $ingSubtotal + $tuslah + $embalase;
                }

                $history = PrescriptionHistory::create([
                    'sale_uid' => $sale->uid,
                    'prescription_uid' => $prescriptionUid,
                    'nama_racikan' => $racikan['nama_racikan'],
                    'jenis_racikan' => $racikan['jenis_racikan'] ?? 'puyer',
                    'jumlah_kemasan' => (int) ($racikan['jumlah_kemasan'] ?? 1),
                    'aturan_pakai' => $racikan['aturan_pakai'] ?? null,
                    'tuslah_fee' => (float) ($racikan['tuslah_fee'] ?? 0),
                    'embalase_fee' => (float) ($racikan['embalase_fee'] ?? 0),
                    'total_harga' => $totalHarga,
                ]);

                foreach ($racikan['ingredients'] ?? [] as $ing) {
                    $product = Product::find($ing['product_uid']);
                    $subtotal = (float) ($ing['subtotal'] ?? 0);
                    $hargaSatuan = (float) ($ing['harga_satuan'] ?? 0);
                    $qty = (float) ($ing['kuantitas'] ?? 0);
                    if ($subtotal <= 0 && $hargaSatuan > 0 && $qty > 0) {
                        $subtotal = $hargaSatuan * $qty;
                    }

                    PrescriptionHistoryIngredient::create([
                        'prescription_history_uid' => $history->uid,
                        'product_uid' => $ing['product_uid'],
                        'nama_produk' => $ing['nama_produk'] ?? $product?->nama ?? 'Unknown',
                        'kuantitas' => $qty,
                        'harga_satuan' => $hargaSatuan,
                        'subtotal' => $subtotal,
                    ]);
                }
            }
        }

        parent::afterSaleCompleted($sale, $payload);
    }
}
