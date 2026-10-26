<?php

namespace App\Domain\Sales\Extensions;

use App\Models\Prescription;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleItemBatch;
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

        if (! empty($payload['prescription'])) {
            $prescriptionData = $payload['prescription'];
            Prescription::create([
                'sale_uid' => $sale->uid,
                'store_uid' => $saleStoreUid,
                'doctor_name' => $prescriptionData['doctor_name'] ?? '',
                'doctor_sip' => $prescriptionData['doctor_sip'] ?? null,
                'patient_name' => $prescriptionData['patient_name'] ?? '',
                'patient_age' => isset($prescriptionData['patient_age']) ? (int) $prescriptionData['patient_age'] : null,
                'patient_address' => $prescriptionData['patient_address'] ?? null,
                'prescription_date' => $prescriptionData['prescription_date'] ?? now()->toDateString(),
                'notes' => $prescriptionData['notes'] ?? null,
                'tuslah_fee' => (float) ($prescriptionData['tuslah_fee'] ?? 0),
                'embalase_fee' => (float) ($prescriptionData['embalase_fee'] ?? 0),
            ]);
        }

        parent::afterSaleCompleted($sale, $payload);
    }
}
