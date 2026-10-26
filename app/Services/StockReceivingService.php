<?php

namespace App\Services;

use App\Http\Requests\StockReceivingBulkRequest;
use App\Http\Requests\StockReceivingRequest;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductStore;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\StockReceivingItem;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\AppProfile;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockReceivingService
{
    public function __construct(private readonly ReceivingPaymentService $paymentService) {}

    public function bulkStore(StockReceivingBulkRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $supplierUid = $validated['supplier_uid'];
        $supplier = Supplier::find($supplierUid)?->nama;

        try {
            $finalReceiving = DB::transaction(function () use ($validated, $request, $supplierUid, $supplier) {
                $nomorPenerimaan = $this->generateNomorPenerimaan();

                $receiving = StockReceiving::create([
                    'store_uid' => StoreContext::uid(),
                    'purchase_order_uid' => $validated['purchase_order_uid'] ?? null,
                    'nomor_penerimaan' => $nomorPenerimaan,
                    'supplier_uid' => $supplierUid,
                    'supplier' => $supplier,
                    'nomor_faktur' => $validated['nomor_faktur'] ?? null,
                    'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                    'catatan' => $validated['catatan'] ?? null,
                    'nilai_faktur' => $validated['nilai_faktur'] ?? null,
                    'status_pembayaran' => $validated['status_pembayaran'] ?? 'pending',
                    'metode_transaksi' => $validated['metode_transaksi'] ?? 'credit',
                    'cash_account_uid' => $validated['cash_account_uid'] ?? null,
                    'nominal_bayar' => $validated['nominal_bayar'] ?? null,
                    'status' => 'draft',
                    'user_uid' => $request->user()->uid,
                ]);

                // Bulk insert items once
                $now = now();
                $rows = collect($validated['items'])->map(fn ($itemData) => [
                    'uid' => (string) Str::uuid(),
                    'store_uid' => StoreContext::uid(),
                    'stock_receiving_uid' => $receiving->uid,
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                    'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                    'margin_baru' => $itemData['margin_baru'] ?? null,
                    'batch_number' => $itemData['batch_number'] ?? null,
                    'expired_date' => $itemData['expired_date'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                StockReceivingItem::insert($rows);

                // Finalize inside the same transaction so a failure rolls back the draft too.
                $dummyRequest = new Request;
                $dummyRequest->setUserResolver(fn () => $request->user());

                $completeResponse = $this->complete($receiving->uid, $dummyRequest);

                if ($completeResponse->getStatusCode() !== 200) {
                    $body = $completeResponse->getData(true);
                    throw ValidationException::withMessages(
                        $body['errors'] ?? ['receiving' => [$body['message'] ?? 'Gagal menyelesaikan penerimaan barang.']]
                    );
                }

                return $this->loadPoQuantityDetails($receiving);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => $e->errors(),
            ], 422);
        }

        ActivityLog::log(
            'create_receiving_bulk',
            "Bulk receiving '{$finalReceiving->nomor_penerimaan}' was created and finalized.",
            $finalReceiving,
            ['new' => $finalReceiving->toArray()]
        );

        return response()->json([
            'message' => 'Penerimaan barang bulk berhasil disimpan dan diselesaikan.',
            'data' => $finalReceiving,
        ], 201);
    }

    public function store(StockReceivingRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = 'draft';

        $supplierUid = $validated['supplier_uid'] ?? null;
        $supplier = $validated['supplier'] ?? null;
        $poId = $validated['purchase_order_uid'] ?? null;

        if ($poId && ! $supplierUid) {
            $po = PurchaseOrder::find($poId);
            if ($po) {
                $supplierUid = $po->supplier_uid;
                $supplier = $po->supplier_name;
            }
        }

        if (! $supplierUid) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => ['supplier_uid' => ['Supplier wajib diisi.']],
            ], 422);
        }

        $receiving = DB::transaction(function () use ($validated, $status, $request, $poId, $supplierUid, $supplier) {
            $nomorPenerimaan = $this->generateNomorPenerimaan();

            $receiving = StockReceiving::create([
                'store_uid' => StoreContext::uid(),
                'purchase_order_uid' => $poId,
                'nomor_penerimaan' => $nomorPenerimaan,
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'nomor_faktur' => $validated['nomor_faktur'] ?? null,
                'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                'catatan' => $validated['catatan'] ?? null,
                'nilai_faktur' => $validated['nilai_faktur'] ?? null,
                'status_pembayaran' => $validated['status_pembayaran'] ?? 'pending',
                'metode_transaksi' => $validated['metode_transaksi'] ?? 'credit',
                'cash_account_uid' => $validated['cash_account_uid'] ?? null,
                'status' => $status,
                'user_uid' => $request->user()->uid,
            ]);

            // Automatically populate items from linked Purchase Order (PO)
            if ($receiving->purchase_order_uid) {
                $po = PurchaseOrder::with('items')->find($receiving->purchase_order_uid);
                if ($po) {
                    $now = now();
                    $rows = $po->items->map(fn ($poItem) => [
                        'uid' => (string) Str::uuid(),
                        'store_uid' => StoreContext::uid(),
                        'stock_receiving_uid' => $receiving->uid,
                        'product_uid' => $poItem->product_uid,
                        'kuantitas' => max(0, $poItem->kuantitas - $poItem->kuantitas_diterima),
                        'harga_beli' => $poItem->harga_estimasi,
                        'update_harga_jual' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();
                    $receiving->items()->insert($rows);
                }
            } elseif (! empty($validated['items'])) {
                $now = now();
                $rows = collect($validated['items'])->map(fn ($itemData) => [
                    'uid' => (string) Str::uuid(),
                    'store_uid' => StoreContext::uid(),
                    'stock_receiving_uid' => $receiving->uid,
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                    'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                    'margin_baru' => $itemData['margin_baru'] ?? null,
                    'batch_number' => $itemData['batch_number'] ?? null,
                    'expired_date' => $itemData['expired_date'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                $receiving->items()->insert($rows);
            }

            return $this->loadPoQuantityDetails($receiving);
        });

        // Activity log
        ActivityLog::log(
            'create_receiving_draft',
            "Draft receiving '{$receiving->nomor_penerimaan}' was created.",
            $receiving,
            ['new' => $receiving->toArray()]
        );

        return $this->responseSuccess($receiving, 'Penerimaan barang berhasil disimpan.', 201);
    }

    public function update(StockReceivingRequest $request, string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang yang sudah selesai tidak dapat diubah.'], 422);
        }

        $validated = $request->validated();

        $updatedReceiving = DB::transaction(function () use ($validated, $receiving) {
            $oldPoId = $receiving->purchase_order_uid;
            $newPoId = array_key_exists('purchase_order_uid', $validated) ? $validated['purchase_order_uid'] : $receiving->purchase_order_uid;

            $newSupplierUid = array_key_exists('supplier_uid', $validated) ? $validated['supplier_uid'] : $receiving->supplier_uid;
            $newSupplier = array_key_exists('supplier', $validated) ? $validated['supplier'] : $receiving->supplier;

            if ($newPoId && ! $newSupplierUid) {
                $po = PurchaseOrder::find($newPoId);
                if ($po) {
                    $newSupplierUid = $po->supplier_uid;
                    $newSupplier = $po->supplier_name;
                }
            }

            if (! $newSupplierUid) {
                abort(response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => ['supplier_uid' => ['Supplier wajib diisi.']],
                ], 422));
            }

            $receiving->update([
                'purchase_order_uid' => $newPoId,
                'supplier_uid' => $newSupplierUid,
                'supplier' => $newSupplier,
                'nomor_faktur' => array_key_exists('nomor_faktur', $validated) ? $validated['nomor_faktur'] : $receiving->nomor_faktur,
                'tanggal_terima' => array_key_exists('tanggal_terima', $validated) ? $validated['tanggal_terima'] : $receiving->tanggal_terima,
                'catatan' => array_key_exists('catatan', $validated) ? $validated['catatan'] : $receiving->catatan,
                'nilai_faktur' => array_key_exists('nilai_faktur', $validated) ? $validated['nilai_faktur'] : $receiving->nilai_faktur,
                'status_pembayaran' => array_key_exists('status_pembayaran', $validated) ? $validated['status_pembayaran'] : $receiving->status_pembayaran,
                'metode_transaksi' => array_key_exists('metode_transaksi', $validated) ? $validated['metode_transaksi'] : $receiving->metode_transaksi,
                'cash_account_uid' => array_key_exists('cash_account_uid', $validated) ? $validated['cash_account_uid'] : $receiving->cash_account_uid,
                'nominal_bayar' => array_key_exists('nominal_bayar', $validated) ? $validated['nominal_bayar'] : $receiving->nominal_bayar,
                'cash_account_uid' => array_key_exists('cash_account_uid', $validated) ? $validated['cash_account_uid'] : $receiving->cash_account_uid,
            ]);

            // If purchase_order_uid changed, delete old items
            if ($newPoId != $oldPoId) {
                $receiving->items()->delete();
            }

            // If purchase_order_uid is set and (changed or items are empty), populate items
            if ($newPoId && ($newPoId != $oldPoId || $receiving->items()->count() === 0)) {
                $po = PurchaseOrder::with('items')->find($newPoId);
                if ($po) {
                    $now = now();
                    $rows = $po->items->map(fn ($poItem) => [
                        'uid' => (string) Str::uuid(),
                        'store_uid' => StoreContext::uid(),
                        'stock_receiving_uid' => $receiving->uid,
                        'product_uid' => $poItem->product_uid,
                        'kuantitas' => max(0, $poItem->kuantitas - $poItem->kuantitas_diterima),
                        'harga_beli' => $poItem->harga_estimasi,
                        'update_harga_jual' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();
                    $receiving->items()->insert($rows);
                }
            }

            return $this->loadPoQuantityDetails($receiving);
        });

        ActivityLog::log(
            'update_receiving_draft',
            "Draft receiving '{$receiving->nomor_penerimaan}' was updated.",
            $updatedReceiving,
            ['new' => $updatedReceiving->toArray()]
        );

        return $this->responseSuccess($updatedReceiving, 'Penerimaan barang berhasil diperbarui.');
    }

    public function updateItems(Request $request, string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang yang sudah selesai tidak dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_uid' => 'required|exists:products,uid',
            'items.*.kuantitas' => 'required|numeric|min:0',
            'items.*.harga_beli' => 'required|integer|min:0',
            'items.*.update_harga_jual' => 'nullable|boolean',
            'items.*.harga_jual_baru' => 'nullable|integer|min:0',
            'items.*.margin_baru' => 'nullable|numeric|min:0',
            'items.*.batch_number' => 'nullable|string',
            'items.*.expired_date' => 'nullable|date',
        ]);

        $updatedReceiving = DB::transaction(function () use ($validated, $receiving) {
            $receiving->items()->delete();

            $now = now();
            $rows = collect($validated['items'])->map(fn ($itemData) => [
                'uid' => (string) Str::uuid(),
                'store_uid' => StoreContext::uid(),
                'stock_receiving_uid' => $receiving->uid,
                'product_uid' => $itemData['product_uid'],
                'kuantitas' => $itemData['kuantitas'],
                'harga_beli' => $itemData['harga_beli'],
                'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                'margin_baru' => $itemData['margin_baru'] ?? null,
                'batch_number' => $itemData['batch_number'] ?? null,
                'expired_date' => $itemData['expired_date'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            $receiving->items()->insert($rows);

            return $this->loadPoQuantityDetails($receiving);
        });

        ActivityLog::log(
            'update_receiving_items',
            "Items for receiving '{$receiving->nomor_penerimaan}' were updated.",
            $updatedReceiving,
            ['new' => $updatedReceiving->toArray()]
        );

        return $this->responseSuccess($updatedReceiving, 'Item penerimaan barang berhasil diperbarui.');
    }

    public function destroy(string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang yang sudah selesai tidak dapat dihapus.'], 422);
        }

        $nomorPenerimaan = $receiving->nomor_penerimaan;
        $oldData = $receiving->toArray();

        DB::transaction(function () use ($receiving) {
            $receiving->items()->delete();
            $receiving->delete();
        });

        ActivityLog::log(
            'delete_receiving_draft',
            "Draft receiving '{$nomorPenerimaan}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Draft penerimaan berhasil dihapus.');
    }

    /**
     * Soft-void a completed stock receiving: reverse the stock it added (compensating
     * StockMovement), decrement the linked PO received quantity, and mark it voided.
     * The GeneralLedgerObserver clears its GL rows automatically via the isVoided() guard.
     *
     * Blocked if there are linked supplier payments or completed purchase returns, since
     * those have their own GL/cash effects that are not auto-reversed here.
     */
    public function void(string $stock_receiving_uid, Request $request): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status !== 'completed') {
            return response()->json(['message' => 'Hanya penerimaan yang sudah selesai yang dapat dibatalkan.'], 422);
        }

        if ($receiving->status === 'void') {
            return response()->json(['message' => 'Penerimaan sudah dibatalkan.'], 422);
        }

        // Guard: linked payments / returns have their own GL & cash effects.
        $linkedPayments = SupplierPayment::withoutGlobalScopes()->where('stock_receiving_uid', $receiving->uid)
            ->where('status', '!=', 'void')
            ->exists();
        if ($linkedPayments) {
            return response()->json([
                'message' => 'Tidak dapat membatalkan penerimaan yang sudah memiliki pembayaran supplier. Batalkan pembayaran terkait terlebih dahulu.',
            ], 422);
        }

        $linkedReturns = PurchaseReturn::withoutGlobalScopes()->where('stock_receiving_uid', $receiving->uid)
            ->where('status', 'completed')
            ->exists();
        if ($linkedReturns) {
            return response()->json([
                'message' => 'Tidak dapat membatalkan penerimaan yang sudah memiliki retur pembelian. Batalkan retur terkait terlebih dahulu.',
            ], 422);
        }

        $storeUid = $receiving->store_uid;
        $userUid = $request->user()->uid;

        DB::transaction(function () use ($receiving, $storeUid, $userUid) {
            $productUids = $receiving->items->pluck('product_uid')->unique()->toArray();
            $products = Product::whereIn('uid', $productUids)
                ->orderBy('uid')
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            $stockMovements = [];
            $now = now();

            foreach ($receiving->items as $item) {
                if ($item->kuantitas <= 0) {
                    continue;
                }
                $product = $products->get($item->product_uid);
                if (! $product || $product->is_jasa) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $stokSesudah = $stokSebelum - $item->kuantitas;

                $rec->stok = $stokSesudah;
                $rec->save();

                $stockMovements[] = [
                    'uid' => (string) Str::uuid(),
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => 'receive_void',
                    'kuantitas' => -$item->kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $receiving->uid,
                    'referensi_tipe' => 'receiving',
                    'alasan' => 'Pembatalan penerimaan barang '.$receiving->nomor_penerimaan,
                    'user_uid' => $userUid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // Reverse the PO received quantity.
                if ($receiving->purchase_order_uid) {
                    $poItem = PurchaseOrderItem::where('purchase_order_uid', $receiving->purchase_order_uid)
                        ->where('product_uid', $product->uid)
                        ->first();
                    if ($poItem) {
                        $poItem->decrement('kuantitas_diterima', $item->kuantitas);
                    }
                }
            }

            if (! empty($stockMovements)) {
                StockMovement::insert($stockMovements);
            }

            $receiving->update([
                'status' => 'void',
                'voided_at' => now(),
            ]);
        });

        ActivityLog::log(
            'void_receiving',
            "Penerimaan barang '{$receiving->nomor_penerimaan}' dibatalkan.",
            $receiving,
            ['stock_receiving_uid' => $receiving->uid]
        );

        return $this->responseSuccess($receiving, 'Penerimaan barang berhasil dibatalkan.');
    }

    public function complete(string $stock_receiving_uid, Request $request): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang sudah selesai.'], 422);
        }

        if ($receiving->items()->count() === 0) {
            return response()->json(['message' => 'Tidak dapat menyelesaikan penerimaan barang tanpa item.'], 422);
        }

        if ($receiving->items()->sum('kuantitas') == 0) {
            return response()->json(['message' => 'Tidak dapat menyelesaikan penerimaan barang dengan total kuantitas 0.'], 422);
        }

        $completedReceiving = DB::transaction(function () use ($receiving, $request) {
            // Re-fetch and lock the receiving inside the transaction, then re-check
            // status to prevent a concurrent double-submit from receiving stock twice.
            $receiving = StockReceiving::whereKey($receiving->uid)->lockForUpdate()->first();

            if ($receiving->status === 'completed') {
                throw ValidationException::withMessages([
                    'status' => ['Penerimaan barang sudah selesai.'],
                ]);
            }

            $receiving->update([
                'status' => 'completed',
            ]);

            $productUids = $receiving->items->pluck('product_uid')->unique()->toArray();

            // 1. Lock all required products upfront, ordered by UID to avoid deadlocks
            $products = Product::whereIn('uid', $productUids)
                ->orderBy('uid')
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            // 2. Load PO items upfront if there's a PO
            $poItems = collect();
            if ($receiving->purchase_order_uid) {
                $poItems = PurchaseOrderItem::where('purchase_order_uid', $receiving->purchase_order_uid)
                    ->whereIn('product_uid', $productUids)
                    ->get()
                    ->keyBy('product_uid');
            }

            $storeUid = StoreContext::uid() ?? $receiving->store_uid;
            $stockMovements = [];
            $now = now();

            foreach ($receiving->items as $item) {
                // Adjust stock and log movement
                $product = $products->get($item->product_uid);
                if ($product) {
                    $isPhysical = ! $product->is_jasa;

                    if ($item->kuantitas > 0) {
                        $rec = $product->stockPriceRecord($storeUid);

                        $stokSebelum = (float) $rec->stok;
                        $stokSesudah = $stokSebelum + $item->kuantitas;

                        if ($isPhysical) {
                            // Update product stock
                            $rec->stok = $stokSesudah;
                        }

                        // Process pricing updates
                        $rec->harga_beli = $item->harga_beli;

                        // Recalculate weighted average cost
                        $currentStock = (float) $rec->stok;
                        $currentAvg = (int) ($rec->harga_beli_avg ?? 0);
                        $incomingQty = (float) $item->kuantitas;
                        $incomingPrice = (int) $item->harga_beli;

                        if ($currentStock <= 0) {
                            // No existing stock, avg = incoming price
                            $rec->harga_beli_avg = $incomingPrice;
                        } else {
                            // Weighted average: (current_stock * current_avg + incoming_qty * incoming_price) / (current_stock + incoming_qty)
                            $totalValue = ($currentStock * $currentAvg) + ($incomingQty * $incomingPrice);
                            $newStock = $currentStock + $incomingQty;
                            $rec->harga_beli_avg = $newStock > 0 ? (int) round($totalValue / $newStock) : $incomingPrice;
                        }

                        $updateHargaJual = filter_var($item->update_harga_jual ?? false, FILTER_VALIDATE_BOOLEAN);
                        if ($updateHargaJual) {
                            if (! empty($item->harga_jual_baru)) {
                                $rec->harga_jual = (int) $item->harga_jual_baru;
                                // Recompute margin explicitly: ProductStore.margin is NOT NULL and
                                // ProductStore has no saving hook (unlike Product) to recompute it.
                                $rec->margin = $rec->harga_beli > 0
                                    ? round((($rec->harga_jual - $rec->harga_beli) / $rec->harga_beli) * 100, 2)
                                    : 0.00;
                            } elseif (isset($item->margin_baru) && $item->margin_baru !== '' && $item->margin_baru !== null) {
                                $rec->margin = (float) $item->margin_baru;
                                if ($rec instanceof ProductStore) {
                                    $rec->harga_jual = (int) round($rec->harga_beli * (1 + $rec->margin / 100));
                                } else {
                                    $rec->harga_jual = 0; // force recalculation via Product observer
                                }
                            } else {
                                if ($rec instanceof ProductStore) {
                                    $rec->harga_jual = (int) round($rec->harga_beli * (1 + ($rec->margin ?? 0) / 100));
                                } else {
                                    $rec->harga_jual = 0; // force recalculation based on existing margin
                                }
                            }
                        }
                        // Tag the Product so ProductObserver logs the price change
                        // with the correct source/reference (observer only fires for Product).
                        $product->price_log_sumber = 'receiving';
                        $product->price_log_referensi_uid = $receiving->uid;

                        $rec->save();

                        if ($isPhysical) {
                            // Log stock movement (collected, bulk-inserted after loop)
                            $stockMovements[] = [
                                'uid' => (string) Str::uuid(),
                                'store_uid' => $storeUid,
                                'product_uid' => $product->uid,
                                'tipe' => 'receive',
                                'kuantitas' => $item->kuantitas,
                                'stok_sebelum' => $stokSebelum,
                                'stok_sesudah' => $stokSesudah,
                                'referensi_uid' => $receiving->uid,
                                'referensi_tipe' => 'receiving',
                                'alasan' => 'Penerimaan barang dari supplier (finalisasi)',
                                'user_uid' => $request->user()->uid,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];

                            $expiredDate = $item->expired_date ? ($item->expired_date instanceof \DateTimeInterface ? $item->expired_date->format('Y-m-d') : (string) $item->expired_date) : null;

                            if (AppProfile::isPharmacy() || ! empty($expiredDate)) {
                                $targetExpiry = $expiredDate ?: now()->addYear()->toDateString();
                                $batch = ProductBatch::findOrCreateOrIncrement(
                                    $item->store_uid ?: $storeUid,
                                    $item->product_uid,
                                    $targetExpiry,
                                    (float) ($item->kuantitas_diterima ?? $item->kuantitas),
                                    $item->harga_beli !== null ? (float) $item->harga_beli : null,
                                    $item->batch_number ?: null
                                );

                                $item->batch_number = $batch->batch_number;
                                $item->expired_date = $batch->expired_date;
                                $item->save();
                            }
                        }
                    }

                    // Update PO item quantity received
                    if ($receiving->purchase_order_uid && $item->kuantitas > 0) {
                        $poItem = $poItems->get($product->uid);
                        if ($poItem) {
                            $poItem->increment('kuantitas_diterima', $item->kuantitas);
                        } else {
                            // Dynamically add new item to the PO
                            PurchaseOrderItem::create([
                                'purchase_order_uid' => $receiving->purchase_order_uid,
                                'product_uid' => $product->uid,
                                'kuantitas' => $item->kuantitas,
                                'kuantitas_diterima' => $item->kuantitas,
                                'harga_estimasi' => $item->harga_beli,
                            ]);

                            // Update PO estimation value
                            $po = PurchaseOrder::find($receiving->purchase_order_uid);
                            if ($po) {
                                $po->increment('nilai_estimasi', $item->kuantitas * $item->harga_beli);
                            }
                        }
                    }
                }
            }

            // Bulk insert all collected stock movements once
            if (! empty($stockMovements)) {
                StockMovement::insert($stockMovements);
            }

            // Update PO status
            if ($receiving->purchase_order_uid) {
                $po = PurchaseOrder::with('items')->find($receiving->purchase_order_uid);
                if ($po) {
                    $allReceived = true;
                    $anyReceived = false;
                    foreach ($po->items as $poItem) {
                        if ($poItem->kuantitas_diterima < $poItem->kuantitas) {
                            $allReceived = false;
                        }
                        if ($poItem->kuantitas_diterima > 0) {
                            $anyReceived = true;
                        }
                    }
                    if ($allReceived) {
                        $po->status = 'received';
                    } elseif ($anyReceived) {
                        $po->status = 'partially_received';
                    } else {
                        $po->status = 'ordered';
                    }
                    $po->save();
                } else {
                }
            }

            // Auto-create a payment when the receiving was completed with a payment:
            // - metode_transaksi = 'cash'                       -> full payment (nilai_faktur or sum of items).
            // - metode_transaksi = 'credit' + nominal_bayar > 0 -> partial payment/down payment.
            // Any payment failure throws and rolls back the whole transaction, so the
            // receiving stays a draft.
            $nominalBayar = null;
            if ($receiving->metode_transaksi === 'cash') {
                $nominalBayar = $receiving->nilai_faktur ?? (int) $receiving->items->sum(fn ($i) => $i->kuantitas * $i->harga_beli);
            } elseif ($receiving->metode_transaksi === 'credit' && ($receiving->nominal_bayar ?? 0) > 0) {
                $nominalBayar = (int) $receiving->nominal_bayar;
            }

            if ($nominalBayar !== null) {
                if (empty($receiving->cash_account_uid)) {
                    throw ValidationException::withMessages([
                        'metode_transaksi' => ['Pembayaran otomatis membutuhkan akun kas. Pilih akun kas pada form penerimaan.'],
                    ]);
                }

                $metodePembayaran = CashAccount::find($receiving->cash_account_uid)?->tipe === 'register' ? 'cash' : 'transfer';

                // skipStatusGuard: status was just set to 'completed' in this same transaction.
                $payment = $this->paymentService->createPayment([
                    'receiving_uid' => $receiving->uid,
                    'jumlah_bayar' => $nominalBayar,
                    'cash_account_uid' => $receiving->cash_account_uid,
                    'tanggal_bayar' => $receiving->tanggal_terima?->toDateString() ?? now()->toDateString(),
                    'metode_pembayaran' => $metodePembayaran,
                    'catatan' => 'Pembayaran otomatis saat penerimaan barang '.$receiving->nomor_penerimaan,
                ], $request->user(), true);

                ActivityLog::log(
                    'create_supplier_payment',
                    "Payment of Rp {$payment->jumlah_bayar} for invoice '{$receiving->nomor_faktur}' was recorded.",
                    $payment,
                    ['new' => $payment->toArray()]
                );
            }

            return $this->loadPoQuantityDetails($receiving);
        });

        ActivityLog::log(
            'finalize_receiving',
            "Stock receiving '{$receiving->nomor_penerimaan}' was finalized.",
            $completedReceiving,
            ['new' => $completedReceiving->toArray()]
        );

        return $this->responseSuccess($completedReceiving, 'Penerimaan barang berhasil diselesaikan.');
    }

    public function loadPoQuantityDetailsPublic(StockReceiving $receiving): StockReceiving
    {
        return $this->loadPoQuantityDetails($receiving);
    }

    private function generateNomorPenerimaan(): string
    {
        do {
            $number = 'RCV-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (StockReceiving::withoutGlobalScopes()->where('nomor_penerimaan', $number)->exists());

        return $number;
    }

    private function loadPoQuantityDetails(StockReceiving $receiving): StockReceiving
    {
        $receiving->load(['items.product', 'user', 'supplier_relationship']);

        if ($receiving->purchase_order_uid) {
            $poItems = PurchaseOrderItem::where('purchase_order_uid', $receiving->purchase_order_uid)
                ->get()
                ->keyBy('product_uid');

            foreach ($receiving->items as $item) {
                $poItem = $poItems->get($item->product_uid);
                if ($poItem) {
                    $item->setAttribute('kuantitas_po', $poItem->kuantitas);
                    $item->setAttribute('kuantitas_diterima_po', $poItem->kuantitas_diterima);
                    $item->setAttribute('sisa_belum_diterima_po', max(0, $poItem->kuantitas - $poItem->kuantitas_diterima));
                } else {
                    $item->setAttribute('kuantitas_po', 0);
                    $item->setAttribute('kuantitas_diterima_po', 0);
                    $item->setAttribute('sisa_belum_diterima_po', 0);
                }
            }
        } else {
            foreach ($receiving->items as $item) {
                $item->setAttribute('kuantitas_po', 0);
                $item->setAttribute('kuantitas_diterima_po', 0);
                $item->setAttribute('sisa_belum_diterima_po', 0);
            }
        }

        return $receiving;
    }

    /**
     * Return a standardized single item/mutation response.
     */
    private function responseSuccess($data = null, string $message = 'Operation successful.', int $code = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'message' => $message,
            'status' => 'success',
        ], $code);
    }
}
