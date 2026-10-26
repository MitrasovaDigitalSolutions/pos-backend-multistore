<?php

namespace App\Domain\Sales\Extensions;

use App\Models\CompoundedItem;
use App\Models\CompoundedItemIngredient;
use App\Models\Prescription;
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
 * FEFO batch allocation, prescription handling, and stock validation.
 */
class PharmacySaleExtension extends RetailSaleExtension
{
    /**
     * Validate that stock is sufficient for all items in the sale transaction,
     * including batch availability for products tracked by batches.
     */
    public function validateStock(Sale $sale): void
    {
        parent::validateStock($sale);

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

        // Compounded items validation
        $compoundedItems = $sale->compounded_items_payload ?? request()->input('compounded_items', []);
        if (is_array($compoundedItems) && ! empty($compoundedItems)) {
            $requiredIngredients = [];
            foreach ($compoundedItems as $cItem) {
                foreach ($cItem['ingredients'] ?? [] as $ing) {
                    $pUid = $ing['product_uid'];
                    $qty = (float) $ing['kuantitas'];
                    $requiredIngredients[$pUid] = ($requiredIngredients[$pUid] ?? 0) + $qty;
                }
            }

            foreach ($requiredIngredients as $productUid => $requiredQty) {
                $product = Product::with('productStores')->find($productUid);
                if (! $product) {
                    throw ValidationException::withMessages([
                        'compounded_items' => ["Bahan produk tidak ditemukan: {$productUid}"],
                    ]);
                }

                $rec = $product->storeRecord($storeUid) ?? $product->stockPriceRecord($storeUid);
                $availableProductStock = (float) ($rec?->stok ?? 0);
                if ($availableProductStock < $requiredQty) {
                    throw ValidationException::withMessages([
                        'compounded_items' => ["Stok bahan {$product->nama} tidak mencukupi. Dibutuhkan: {$requiredQty}, tersedia: {$availableProductStock}."],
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
                            'compounded_items' => ["Stok batch bahan {$product->nama} tidak mencukupi. Sisa stok batch aktif: {$activeBatchStock}."],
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

        // Deduct stock for compounded items
        $compoundedItems = $sale->compounded_items_payload ?? request()->input('compounded_items', []);
        if (is_array($compoundedItems) && ! empty($compoundedItems)) {
            $firstSaleItemUid = $sale->items->first()?->uid;

            foreach ($compoundedItems as $cItem) {
                $racikanName = $cItem['nama_racikan'] ?? 'Racikan';

                foreach ($cItem['ingredients'] ?? [] as $ing) {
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

        parent::deductStock($sale, $cashier);
    }

    /**
     * Optional domain hook executed after transaction record and payment are saved.
     */
    public function afterSaleCompleted(Sale $sale, array $payload): void
    {
        $saleStoreUid = $sale->store_uid
            ?? (StoreContext::enabled() && StoreContext::uid() ? StoreContext::uid() : null)
            ?? ($sale->user?->store_uid);

        $prescription = null;
        if (! empty($payload['prescription'])) {
            $prescriptionData = $payload['prescription'];
            $prescription = Prescription::create([
                'sale_uid' => $sale->uid,
                'store_uid' => $saleStoreUid,
                'doctor_name' => $prescriptionData['doctor_name'] ?? null,
                'doctor_sip' => $prescriptionData['doctor_sip'] ?? null,
                'patient_name' => $prescriptionData['patient_name'] ?? null,
                'patient_age' => isset($prescriptionData['patient_age']) ? (int) $prescriptionData['patient_age'] : null,
                'patient_address' => $prescriptionData['patient_address'] ?? null,
                'prescription_date' => $prescriptionData['prescription_date'] ?? now()->toDateString(),
                'notes' => $prescriptionData['notes'] ?? null,
                'tuslah_fee' => (float) ($prescriptionData['tuslah_fee'] ?? 0),
                'embalase_fee' => (float) ($prescriptionData['embalase_fee'] ?? 0),
            ]);
        }

        if (! empty($payload['compounded_items'])) {
            foreach ($payload['compounded_items'] as $itemData) {
                $compoundedItem = CompoundedItem::create([
                    'sale_uid' => $sale->uid,
                    'prescription_uid' => $prescription?->uid,
                    'nama_racikan' => $itemData['nama_racikan'],
                    'jenis_racikan' => $itemData['jenis_racikan'] ?? 'puyer',
                    'jumlah_kemasan' => (int) ($itemData['jumlah_kemasan'] ?? 1),
                    'aturan_pakai' => $itemData['aturan_pakai'] ?? null,
                    'tuslah_fee' => (float) ($itemData['tuslah_fee'] ?? 0),
                    'embalase_fee' => (float) ($itemData['embalase_fee'] ?? 0),
                    'total_harga' => (float) ($itemData['total_harga'] ?? 0),
                ]);

                foreach ($itemData['ingredients'] ?? [] as $ingredientData) {
                    $product = Product::find($ingredientData['product_uid']);
                    CompoundedItemIngredient::create([
                        'compounded_item_uid' => $compoundedItem->uid,
                        'product_uid' => $ingredientData['product_uid'],
                        'nama_produk' => $ingredientData['nama_produk'] ?? $product?->nama ?? 'Unknown',
                        'kuantitas' => (float) $ingredientData['kuantitas'],
                        'dosis_per_kemasan' => $ingredientData['dosis_per_kemasan'] ?? null,
                        'harga_satuan' => (float) ($ingredientData['harga_satuan'] ?? 0),
                        'subtotal' => (float) ($ingredientData['subtotal'] ?? 0),
                    ]);
                }
            }
        }

        parent::afterSaleCompleted($sale, $payload);
    }
}
