<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockReceivingBulkRequest;
use App\Http\Requests\StockReceivingRequest;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\ActivityLog;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockReceivingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StockReceiving::query()->with(['user', 'supplier_relationship']);

        // Filter status
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        // Filter supplier_uid
        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        // Filter purchase_order_uid
        if ($request->filled('purchase_order_uid')) {
            $query->where('purchase_order_uid', $request->input('purchase_order_uid'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_penerimaan', 'ilike', "%{$keyword}%")
                  ->orWhere('supplier', 'ilike', "%{$keyword}%")
                  ->orWhere('nomor_faktur', 'ilike', "%{$keyword}%")
                  ->orWhereHas('supplier_relationship', function ($supQuery) use ($keyword) {
                      $supQuery->where('nama', 'ilike', "%{$keyword}%");
                  });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_penerimaan', 'supplier', 'nomor_faktur'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $receivings = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($receivings);
    }

    public function debtIndex(Request $request): JsonResponse
    {
        $query = StockReceiving::query()
        ->with(['user', 'supplier_relationship'])
        ->where('status_pembayaran', 'pending');

        if ($request->filled('tanggal_dari')) {
            $query->whereDate('tanggal_terima', '>=', $request->input('from'));
        }

        if ($request->filled('tanggal_sampai')) {
            $query->whereDate('tanggal_terima', '<=', $request->input('to'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_penerimaan', 'ilike', "%{$keyword}%")
                  ->orWhere('supplier', 'ilike', "%{$keyword}%")
                  ->orWhere('nomor_faktur', 'ilike', "%{$keyword}%")
                  ->orWhereHas('supplier_relationship', function ($supQuery) use ($keyword) {
                      $supQuery->where('nama', 'ilike', "%{$keyword}%");
                  });
            });
        }

        $sortBy = $request->input('sort_by', 'tanggal_terima');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSortColumns = ['created_at', 'tanggal_terima', 'nomor_penerimaan', 'supplier', 'nomor_faktur', 'nilai_faktur'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('tanggal_terima', 'asc');
        }

        $receivings = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($receivings);
    }

    public function bulkStore(StockReceivingBulkRequest $request): JsonResponse
    {
        $validated = $request->validated();
        
        $supplierUid = $validated['supplier_uid'];
        $supplier = \App\Models\Supplier::find($supplierUid)?->nama;

        $completedReceiving = DB::transaction(function () use ($validated, $request, $supplierUid, $supplier) {
            $nomorPenerimaan = $this->generateNomorPenerimaan();

            $receiving = StockReceiving::create([
                'store_uid' => $request->user()->store_uid,
                'nomor_penerimaan' => $nomorPenerimaan,
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'nomor_faktur' => $validated['nomor_faktur'] ?? null,
                'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                'catatan' => $validated['catatan'] ?? null,
                'nilai_faktur' => $validated['nilai_faktur'] ?? null,
                'status_pembayaran' => $validated['status_pembayaran'] ?? 'pending',
                'status' => 'draft', // Create as draft first, then complete
                'user_uid' => $request->user()->uid,
            ]);

            foreach ($validated['items'] as $itemData) {
                $receiving->items()->create([
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                    'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                    'margin_baru' => $itemData['margin_baru'] ?? null,
                ]);
            }

            // We inline a call to complete the receiving right away
            // But we must simulate the Request since $this->complete expects one.
            // A simpler approach is just doing the complete logic here, 
            // but to avoid duplicating the huge block in complete():
            
            // First we need to return the draft, but wait, the prompt asks to create it with status='completed' 
            // and actually run the logic. Let's do it cleanly by calling the same logic.
            
            return $receiving;
        });

        // Now call complete
        $dummyRequest = new Request();
        $dummyRequest->setUserResolver(fn() => $request->user());
        
        $completeResponse = $this->complete($completedReceiving->uid, $dummyRequest);
        
        if ($completeResponse->getStatusCode() !== 200) {
            // If it failed for some reason, throw to rollback or handle
            return $completeResponse;
        }

        // Return the final data as 201
        $finalReceiving = json_decode($completeResponse->getContent(), true)['data'] ?? [];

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

        if ($poId && !$supplierUid) {
            $po = PurchaseOrder::find($poId);
            if ($po) {
                $supplierUid = $po->supplier_uid;
                $supplier = $po->supplier_name;
            }
        }

        if (!$supplierUid) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => ['supplier_uid' => ['Supplier wajib diisi.']]
            ], 422);
        }

        $receiving = DB::transaction(function () use ($validated, $status, $request, $poId, $supplierUid, $supplier) {
            $nomorPenerimaan = $this->generateNomorPenerimaan();

            $receiving = StockReceiving::create([
                'store_uid' => $request->user()->store_uid,
                'purchase_order_uid' => $poId,
                'nomor_penerimaan' => $nomorPenerimaan,
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'nomor_faktur' => $validated['nomor_faktur'] ?? null,
                'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                'catatan' => $validated['catatan'] ?? null,
                'nilai_faktur' => $validated['nilai_faktur'] ?? null,
                'status_pembayaran' => $validated['status_pembayaran'] ?? 'pending',
                'status' => $status,
                'user_uid' => $request->user()->uid,
            ]);

            // Automatically populate items from linked Purchase Order (PO)
            if ($receiving->purchase_order_uid) {
                $po = PurchaseOrder::with('items')->find($receiving->purchase_order_uid);
                if ($po) {

                    foreach ($po->items as $poItem) {
                        $sisa = max(0, $poItem->kuantitas - $poItem->kuantitas_diterima);
                        $receiving->items()->create([
                            'product_uid' => $poItem->product_uid,
                            'kuantitas' => $sisa,
                            'harga_beli' => $poItem->harga_estimasi,
                            'update_harga_jual' => false,
                        ]);
                    }
                }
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

    public function show(string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        $receiving = $this->loadPoQuantityDetails($receiving);

        return $this->responseSuccess($receiving, 'Detail penerimaan barang.');
    }

    public function update(StockReceivingRequest $request, string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang yang sudah selesai tidak dapat diubah.'], 422);
        }

        $validated = $request->validated();

        $updatedReceiving = DB::transaction(function () use ($validated, $receiving) {
            $oldPoId = $receiving->purchase_order_uid;
            $newPoId = array_key_exists('purchase_order_uid', $validated) ? $validated['purchase_order_uid'] : $receiving->purchase_order_uid;
            
            $newSupplierUid = array_key_exists('supplier_uid', $validated) ? $validated['supplier_uid'] : $receiving->supplier_uid;
            $newSupplier = array_key_exists('supplier', $validated) ? $validated['supplier'] : $receiving->supplier;

            if ($newPoId && !$newSupplierUid) {
                $po = PurchaseOrder::find($newPoId);
                if ($po) {
                    $newSupplierUid = $po->supplier_uid;
                    $newSupplier = $po->supplier_name;
                }
            }

            if (!$newSupplierUid) {
                abort(response()->json([
                    'message' => 'The given data was invalid.',
                    'errors' => ['supplier_uid' => ['Supplier wajib diisi.']]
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
            ]);

            // If purchase_order_uid changed, delete old items
            if ($newPoId != $oldPoId) {
                $receiving->items()->delete();
            }

            // If purchase_order_uid is set and (changed or items are empty), populate items
            if ($newPoId && ($newPoId != $oldPoId || $receiving->items()->count() === 0)) {
                $po = PurchaseOrder::with('items')->find($newPoId);
                if ($po) {

                    foreach ($po->items as $poItem) {
                        $sisa = max(0, $poItem->kuantitas - $poItem->kuantitas_diterima);
                        $receiving->items()->create([
                            'product_uid' => $poItem->product_uid,
                            'kuantitas' => $sisa,
                            'harga_beli' => $poItem->harga_estimasi,
                            'update_harga_jual' => false,
                        ]);
                    }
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

        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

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
        ]);

        $purchaseOrderId = $receiving->purchase_order_uid;
        if ($purchaseOrderId) {
            $po = PurchaseOrder::with('items')->find($purchaseOrderId);
            if (!$po) {
                return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
            }

            foreach ($validated['items'] as $itemData) {
                $poItem = $po->items->where('product_uid', $itemData['product_uid'])->first();
                if ($poItem) {
                    $sisa = max(0, $poItem->kuantitas - $poItem->kuantitas_diterima);
                    if ($itemData['kuantitas'] > $sisa) {
                        return response()->json([
                            'message' => "Kuantitas penerimaan untuk produk {$poItem->product->nama} ({$itemData['kuantitas']}) melebihi sisa PO ({$sisa})."
                        ], 422);
                    }
                }
            }
        }

        $updatedReceiving = DB::transaction(function () use ($validated, $receiving) {
            $receiving->items()->delete();

            foreach ($validated['items'] as $itemData) {
                $receiving->items()->create([
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                    'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                    'margin_baru' => $itemData['margin_baru'] ?? null,
                ]);
            }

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

    public function updatePaymentStatus(Request $request, string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'status_pembayaran' => 'required|string|in:pending,paid',
        ]);

        $oldStatus = $receiving->status_pembayaran;
        $receiving->update([
            'status_pembayaran' => $validated['status_pembayaran'],
        ]);

        ActivityLog::log(
            'update_receiving_payment',
            "Invoice '{$receiving->nomor_faktur}' payment status updated from '{$oldStatus}' to '{$receiving->status_pembayaran}'.",
            $receiving,
            ['old' => ['status_pembayaran' => $oldStatus], 'new' => ['status_pembayaran' => $receiving->status_pembayaran]]
        );

        return $this->responseSuccess($receiving, 'Status pembayaran faktur berhasil diperbarui.');
    }

    public function comparePrices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
        ]);

        $results = [];

        $productUids = array_column($validated['items'], 'product_uid');
        $products = Product::whereIn('uid', $productUids)->get()->keyBy('uid');

        foreach ($validated['items'] as $itemData) {
            $product = $products->get($itemData['product_uid']);
            if (!$product) {
                continue;
            }

            $hargaBeliLama = (int) $product->harga_beli;
            $hargaBeliBaru = (int) $itemData['harga_beli'];
            $hargaJualLama = (int) $product->harga_jual;
            $marginLama = (float) $product->margin;

            if ($marginLama > 0) {
                $hargaJualSaran = (int) round($hargaBeliBaru * (1 + $marginLama / 100));
            } else {
                $hargaJualSaran = $hargaJualLama;
            }

            $selisihHargaBeli = $hargaBeliBaru - $hargaBeliLama;
            $perluAlert = $hargaBeliBaru > $hargaBeliLama;

            $results[] = [
                'product_uid' => $product->uid,
                'nama' => $product->nama,
                'harga_beli_lama' => $hargaBeliLama,
                'harga_beli_baru' => $hargaBeliBaru,
                'harga_jual_lama' => $hargaJualLama,
                'margin_lama' => $marginLama,
                'harga_jual_saran' => $hargaJualSaran,
                'selisih_harga_beli' => $selisihHargaBeli,
                'perlu_alert' => $perluAlert,
            ];
        }

        return response()->json([
            'data' => $results
        ]);
    }

    public function complete(string $stock_receiving_uid, Request $request): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        if ($receiving->status === 'completed') {
            return response()->json(['message' => 'Penerimaan barang sudah selesai.'], 422);
        }

        if ($receiving->items()->count() === 0) {
            return response()->json(['message' => 'Tidak dapat menyelesaikan penerimaan barang tanpa item.'], 422);
        }

        if ($receiving->items()->sum('kuantitas') === 0) {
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

            foreach ($receiving->items as $item) {
                // Adjust stock and log movement
                $product = $products->get($item->product_uid);
                if ($product) {
                    $isPhysical = !$product->is_jasa;

                    if ($item->kuantitas > 0) {
                        $stokSebelum = $product->stok;
                        $stokSesudah = $stokSebelum + $item->kuantitas;

                        if ($isPhysical) {
                            // Update product stock
                            $product->stok = $stokSesudah;
                        }

                        // Process pricing updates
                        $product->harga_beli = $item->harga_beli;

                        // Recalculate weighted average cost
                        $currentStock = (float) $product->stok;
                        $currentAvg = (int) ($product->harga_beli_avg ?? 0);
                        $incomingQty = (float) $item->kuantitas;
                        $incomingPrice = (int) $item->harga_beli;

                        if ($currentStock <= 0) {
                            // No existing stock, avg = incoming price
                            $product->harga_beli_avg = $incomingPrice;
                        } else {
                            // Weighted average: (current_stock * current_avg + incoming_qty * incoming_price) / (current_stock + incoming_qty)
                            $totalValue = ($currentStock * $currentAvg) + ($incomingQty * $incomingPrice);
                            $newStock = $currentStock + $incomingQty;
                            $product->harga_beli_avg = $newStock > 0 ? (int) round($totalValue / $newStock) : $incomingPrice;
                        }

                        // Pass details to ProductObserver
                        $product->price_log_sumber = 'receiving';
                        $product->price_log_referensi_uid = $receiving->uid;

                        $updateHargaJual = filter_var($item->update_harga_jual ?? false, FILTER_VALIDATE_BOOLEAN);
                        if ($updateHargaJual) {
                            if (!empty($item->harga_jual_baru)) {
                                $product->harga_jual = (int)$item->harga_jual_baru;
                                $product->margin = null;
                            } elseif (isset($item->margin_baru) && $item->margin_baru !== '' && $item->margin_baru !== null) {
                                $product->margin = (float)$item->margin_baru;
                                $product->harga_jual = 0; // force recalculation
                            } else {
                                $product->harga_jual = 0; // force recalculation based on existing margin
                            }
                        }
                        $product->save();

                        if ($isPhysical) {
                            // Log stock movement
                            StockMovement::create([
                                'store_uid' => $request->user()->store_uid,
                                'product_uid' => $product->uid,
                                'tipe' => 'receive',
                                'kuantitas' => $item->kuantitas,
                                'stok_sebelum' => $stokSebelum,
                                'stok_sesudah' => $stokSesudah,
                                'referensi_uid' => $receiving->uid,
                                'referensi_tipe' => 'receiving',
                                'alasan' => 'Penerimaan barang dari supplier (finalisasi)',
                                'user_uid' => $request->user()->uid,
                            ]);
                        }
                    }

                    // Update PO item quantity received
                    if ($receiving->purchase_order_uid && $item->kuantitas > 0) {
                        \Log::info("SR COMPLETE: PO UID = " . $receiving->purchase_order_uid);
                        \Log::info("SR COMPLETE: Product UID = " . $product->uid);
                        
                        $poItem = $poItems->get($product->uid);
                        if ($poItem) {
                            \Log::info("SR COMPLETE: Found PO item. Old Qty received = " . $poItem->kuantitas_diterima . ", Incrementing by: " . $item->kuantitas);
                            $poItem->increment('kuantitas_diterima', $item->kuantitas);
                            \Log::info("SR COMPLETE: New Qty received = " . $poItem->fresh()->kuantitas_diterima);
                        } else {
                            \Log::info("SR COMPLETE: NOT FOUND PO item!");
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

            // Update PO status
            if ($receiving->purchase_order_uid) {
                $po = PurchaseOrder::with('items')->find($receiving->purchase_order_uid);
                if ($po) {
                    \Log::info("SR COMPLETE: PO Status Update, items count = " . $po->items->count());
                    $allReceived = true;
                    $anyReceived = false;
                    foreach ($po->items as $poItem) {
                        \Log::info("SR COMPLETE: PO Item: Product=" . $poItem->product_uid . ", QtyOrdered=" . $poItem->kuantitas . ", QtyReceived=" . $poItem->kuantitas_diterima);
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
                    \Log::info("SR COMPLETE: Final PO Status set to = " . $po->status);
                    $po->save();
                } else {
                    \Log::info("SR COMPLETE: PO Status Update failed, PO not found");
                }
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

    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string',
            'purchase_order_uid' => 'nullable|string|exists:purchase_orders,uid',
        ]);

        $product = Product::where('barcode', $validated['barcode'])
            ->where('status', '!=', 'archived')
            ->first();
        if (!$product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $poItemInfo = null;
        if (!empty($validated['purchase_order_uid'])) {
            $poItem = PurchaseOrderItem::where('purchase_order_uid', $validated['purchase_order_uid'])
                ->where('product_uid', $product->uid)
                ->first();
            
            if ($poItem) {
                $poItemInfo = [
                    'kuantitas_dipesan' => $poItem->kuantitas,
                    'kuantitas_sudah_diterima' => $poItem->kuantitas_diterima,
                    'sisa' => max(0, $poItem->kuantitas - $poItem->kuantitas_diterima),
                    'harga_estimasi' => $poItem->harga_estimasi,
                ];
            }
        }

        return response()->json([
            'product' => [
                'uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'harga_beli_terakhir' => $product->harga_beli,
                'harga_jual' => $product->harga_jual,
            ],
            'po_item' => $poItemInfo,
        ]);
    }

    private function generateNomorPenerimaan(): string
    {
        do {
            $number = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (StockReceiving::where('nomor_penerimaan', $number)->exists());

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
}
