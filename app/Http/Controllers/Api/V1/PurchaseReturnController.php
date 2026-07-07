<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseReturnRequest;
use App\Models\PurchaseReturn;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\PurchaseReturnSettlement;
use App\Models\ActivityLog;
use App\Models\StockReceiving;
use App\Models\PurchaseReturnItem;
use App\Models\SupplierPayment;
use App\Models\SupplierCredit;
use App\Models\StockReceivingItem;
use App\Http\Requests\PurchaseReturnBulkRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PurchaseReturn::query()->with(['user', 'supplier', 'stockReceiving']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        if ($request->filled('stock_receiving_uid')) {
            $query->where('stock_receiving_uid', $request->input('stock_receiving_uid'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_retur', '>=', $request->string('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_retur', '<=', $request->string('end_date'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_retur', 'ilike', "%{$keyword}%")
                  ->orWhereHas('supplier', function ($supQuery) use ($keyword) {
                      $supQuery->where('nama', 'ilike', "%{$keyword}%");
                  });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_retur', 'tanggal_retur', 'total_nominal'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $returns = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($returns);
    }

    public function store(PurchaseReturnRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $stockReceivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'] ?? null;

        if ($stockReceivingId) {
            $receiving = \App\Models\StockReceiving::find($stockReceivingId);
            if (!$receiving) {
                return response()->json(['message' => 'Penerimaan barang tidak ditemukan.'], 404);
            }
            if ($receiving->status !== 'completed') {
                return response()->json(['message' => 'Tidak dapat melakukan retur pada penerimaan barang yang belum selesai.'], 422);
            }
        }

        $return = DB::transaction(function () use ($validated, $request, $stockReceivingId) {
            $nomorRetur = $this->generateNomorRetur();

            $return = PurchaseReturn::create([
                'store_uid' => $request->user()->store_uid,
                'nomor_retur' => $nomorRetur,
                'stock_receiving_uid' => $stockReceivingId,
                'supplier_uid' => $validated['supplier_uid'],
                'tanggal_retur' => $validated['tanggal_retur'],
                'total_nominal' => 0,
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'draft',
                'user_uid' => $request->user()->uid,
            ]);

            return $return->load(['items.product', 'user', 'supplier', 'stockReceiving']);
        });

        ActivityLog::log(
            'create_purchase_return_draft',
            "Draft Purchase Return '{$return->nomor_retur}' was created.",
            $return,
            ['new' => $return->toArray()]
        );

        return $this->responseSuccess($return, 'Draft retur pembelian berhasil disimpan.', 201);
    }

    public function bulkStore(PurchaseReturnBulkRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $stockReceivingId = $validated['stock_receiving_uid'];

        $receiving = StockReceiving::with('items')->find($stockReceivingId);
        if (!$receiving || !in_array($receiving->status, ['completed', 'partial'])) {
            return response()->json(['message' => 'Tidak dapat melakukan retur pada penerimaan barang yang belum selesai atau tidak valid.'], 422);
        }

        $finalizedReturn = DB::transaction(function () use ($validated, $request, $receiving, $stockReceivingId) {
            $nomorRetur = $this->generateNomorRetur();

            // Calculate total nominal
            $totalNominal = 0;
            foreach ($validated['items'] as $itemData) {
                $totalNominal += $itemData['kuantitas'] * $itemData['harga_beli'];
            }

            // Create draft return
            $return = PurchaseReturn::create([
                'store_uid' => $request->user()->store_uid,
                'nomor_retur' => $nomorRetur,
                'stock_receiving_uid' => $stockReceivingId,
                'supplier_uid' => $validated['supplier_uid'],
                'tanggal_retur' => $validated['tanggal_retur'],
                'total_nominal' => $totalNominal,
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'draft',
                'user_uid' => $request->user()->uid,
            ]);

            // Insert items
            foreach ($validated['items'] as $itemData) {
                $return->items()->create([
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'alasan' => $itemData['alasan'] ?? null,
                ]);
            }

            // Eager load items for finalize logic
            $return->load('items');

            // --- FINALIZE LOGIC ---
            $resolutionType = $validated['resolution_type'];

            if ($resolutionType === 'refund') {
                if (in_array($receiving->status_pembayaran, ['pending', 'unpaid'])) {
                     throw ValidationException::withMessages(['message' => 'Tidak dapat melakukan refund tunai pada penerimaan barang yang belum dibayar.']);
                }
            }

            // 1. Deduct stock and log stock movement
            $productUids = collect($validated['items'])->pluck('product_uid')->unique()->toArray();
            $products = Product::whereIn('uid', $productUids)
                ->orderBy('uid')
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            $alreadyReturned = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($stockReceivingId) {
                $query->where('stock_receiving_uid', $stockReceivingId)
                      ->where('status', 'completed');
            })
                ->groupBy('product_uid')
                ->select('product_uid', DB::raw('SUM(kuantitas) as total_returned'))
                ->pluck('total_returned', 'product_uid')
                ->toArray();

            foreach ($return->items as $item) {
                $rcvItem = $receiving->items->where('product_uid', $item->product_uid)->first();
                $received = $rcvItem ? $rcvItem->kuantitas : 0;
                $maxReturnable = max(0, $received - ($alreadyReturned[$item->product_uid] ?? 0));

                if ($item->kuantitas > $maxReturnable) {
                    throw ValidationException::withMessages([
                        'items' => ["Kuantitas retur untuk salah satu produk melebihi yang dapat diretur ({$maxReturnable})."],
                    ]);
                }
            }

            foreach ($return->items as $item) {
                $product = $products->get($item->product_uid);
                if ($product) {
                    $stokSebelum = $product->stok;
                    $stokSesudah = $stokSebelum - $item->kuantitas;

                    if ($stokSesudah < 0) {
                        throw ValidationException::withMessages([
                            'items' => ["Stok {$product->nama} tidak cukup untuk diretur. Sisa stok: {$stokSebelum}."],
                        ]);
                    }

                    $product->stok = $stokSesudah;
                    $product->save();

                    StockMovement::create([
                        'store_uid' => $request->user()->store_uid,
                        'product_uid' => $product->uid,
                        'tipe' => 'retur',
                        'kuantitas' => -$item->kuantitas,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $return->uid,
                        'referensi_tipe' => 'purchase_return',
                        'alasan' => 'Retur barang ke supplier: ' . $return->nomor_retur,
                        'user_uid' => $request->user()->uid,
                    ]);
                }
            }

            // 2. Log purchase return settlement for refund / credit
            $nomorTransaksi = 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
            
            if ($resolutionType === 'refund') {
                $totalPaid = (int) SupplierPayment::where('stock_receiving_uid', $stockReceivingId)
                    ->where('status', '!=', 'void')
                    ->sum('jumlah_bayar');

                $cashRefund = min((int) $return->total_nominal, $totalPaid);
                $creditRemainder = (int) $return->total_nominal - $cashRefund;

                if ($cashRefund > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => $request->user()->store_uid,
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'refund',
                        'amount' => $cashRefund,
                        'cash_account_uid' => $validated['cash_account_uid'],
                        'nomor_transaksi' => $nomorTransaksi,
                        'status' => 'completed',
                    ]);
                }

                if ($creditRemainder > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => $request->user()->store_uid,
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditRemainder,
                        'target_receiving_uid' => $stockReceivingId,
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit') {
                PurchaseReturnSettlement::create([
                    'store_uid' => $request->user()->store_uid,
                    'purchase_return_uid' => $return->uid,
                    'resolution_type' => 'credit',
                    'amount' => $return->total_nominal,
                    'target_receiving_uid' => $stockReceivingId,
                    'nomor_transaksi' => $nomorTransaksi,
                    'status' => 'completed',
                ]);
            } elseif ($resolutionType === 'credit_note') {
                SupplierCredit::create([
                    'store_uid' => $request->user()->store_uid,
                    'supplier_uid' => $return->supplier_uid,
                    'amount' => $return->total_nominal,
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Credit note dari retur {$return->nomor_retur}",
                ]);
            } elseif ($resolutionType === 'exchange') {
                $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                while (StockReceiving::where('nomor_penerimaan', $exchNo)->exists()) {
                    $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                }

                $newReceiving = StockReceiving::create([
                    'store_uid' => $request->user()->store_uid,
                    'purchase_order_uid' => $receiving->purchase_order_uid ?? null,
                    'nomor_penerimaan' => $exchNo,
                    'supplier_uid' => $return->supplier_uid,
                    'supplier' => $return->supplier?->nama ?? '',
                    'nomor_faktur' => 'EXCH-' . $return->nomor_retur,
                    'tanggal_terima' => now()->toDateString(),
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Penerimaan tukar barang dari retur {$return->nomor_retur}",
                    'nilai_faktur' => $return->total_nominal,
                    'status_pembayaran' => 'paid',
                    'status' => 'draft',
                    'user_uid' => $request->user()->uid,
                ]);

                foreach ($return->items as $item) {
                    $newReceiving->items()->create([
                        'product_uid' => $item->product_uid,
                        'kuantitas' => $item->kuantitas,
                        'harga_beli' => $item->harga_beli,
                    ]);
                }
            }

            // 3. Mark return status as completed
            $return->update([
                'status' => 'completed',
                'resolution_type' => $resolutionType,
                'catatan_penyelesaian' => $validated['catatan_penyelesaian'] ?? null,
            ]);

            return $return;
        });

        ActivityLog::log(
            'create_purchase_return_bulk',
            "Bulk Purchase Return '{$finalizedReturn->nomor_retur}' was created and finalized.",
            $finalizedReturn,
            ['new' => $finalizedReturn->toArray()]
        );

        return $this->responseSuccess($finalizedReturn->load(['items.product', 'user', 'supplier']), 'Retur pembelian berhasil dibuat dan diselesaikan.', 201);
    }

    public function show(string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::with(['items.product', 'user', 'supplier', 'stockReceiving'])->find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($return, 'Detail retur pembelian.');
    }

    public function update(PurchaseReturnRequest $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat diubah.'], 422);
        }

        $validated = $request->validated();
        $stockReceivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'] ?? $return->stock_receiving_uid;

        if ($stockReceivingId) {
            $receiving = StockReceiving::find($stockReceivingId);
            if (!$receiving) {
                return response()->json(['message' => 'Penerimaan barang tidak ditemukan.'], 404);
            }
            if ($receiving->status !== 'completed') {
                return response()->json(['message' => 'Tidak dapat melakukan retur pada penerimaan barang yang belum selesai.'], 422);
            }
        }

        $updatedReturn = DB::transaction(function () use ($validated, $return, $stockReceivingId) {
            $return->update([
                'stock_receiving_uid' => $stockReceivingId,
                'supplier_uid' => $validated['supplier_uid'] ?? $return->supplier_uid,
                'tanggal_retur' => $validated['tanggal_retur'] ?? $return->tanggal_retur,
                'catatan' => $validated['catatan'] ?? $return->catatan,
            ]);

            return $return->load(['items.product', 'user', 'supplier', 'stockReceiving']);
        });

        ActivityLog::log(
            'update_purchase_return_draft',
            "Draft Purchase Return '{$return->nomor_retur}' was updated.",
            $updatedReturn,
            ['new' => $updatedReturn->toArray()]
        );

        return $this->responseSuccess($updatedReturn, 'Retur pembelian berhasil diperbarui.');
    }

    public function destroy(string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat dihapus.'], 422);
        }

        $nomorRetur = $return->nomor_retur;
        $oldData = $return->toArray();

        DB::transaction(function () use ($return) {
            $return->items()->delete();
            $return->delete();
        });

        ActivityLog::log(
            'delete_purchase_return_draft',
            "Draft Purchase Return '{$nomorRetur}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Draft retur pembelian berhasil dihapus.');
    }

    public function finalize(Request $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::with('items')->find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat difinalisasi.'], 422);
        }

        $validated = $request->validate([
            'impact_type' => 'required_without:resolution_type|string|in:refund,credit,credit_note,exchange',
            'resolution_type' => 'required_without:impact_type|string|in:refund,credit,credit_note,exchange',
            'cash_account_uid' => 'required_if:impact_type,refund|required_if:resolution_type,refund|nullable|string|exists:cash_accounts,uid',
            'stock_receiving_uid' => 'required_if:impact_type,credit|nullable|string|exists:stock_receivings,uid',
            'catatan_penyelesaian' => 'nullable|string',
        ]);

        $resolutionType = $validated['resolution_type'] ?? $validated['impact_type'];

        if ($resolutionType === 'refund' && $return->stock_receiving_uid) {
            $receiving = $return->stockReceiving;
            if ($receiving && in_array($receiving->status_pembayaran, ['pending', 'unpaid'])) {
                return response()->json([
                    'message' => 'Tidak dapat melakukan refund tunai pada penerimaan barang yang belum dibayar.'
                ], 422);
            }
        }

        $finalizedReturn = DB::transaction(function () use ($validated, $resolutionType, $return, $request) {
            // 1. Deduct stock and log stock movement
            $productUids = $return->items->pluck('product_uid')->unique()->toArray();
            $products = Product::whereIn('uid', $productUids)
                ->orderBy('uid')
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            // Re-check returnable quantity at finalize time (under lock) to prevent
            // two concurrently-finalized returns from jointly exceeding what was received.
            if ($return->stock_receiving_uid) {
                $receiving = StockReceiving::with('items')
                    ->find($return->stock_receiving_uid);

                if ($receiving) {
                    $alreadyReturned = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($return) {
                        $query->where('stock_receiving_uid', $return->stock_receiving_uid)
                              ->where('status', 'completed')
                              ->where('uid', '!=', $return->uid);
                    })
                        ->groupBy('product_uid')
                        ->select('product_uid', DB::raw('SUM(kuantitas) as total_returned'))
                        ->pluck('total_returned', 'product_uid')
                        ->toArray();

                    foreach ($return->items as $item) {
                        $rcvItem = $receiving->items->where('product_uid', $item->product_uid)->first();
                        $received = $rcvItem ? $rcvItem->kuantitas : 0;
                        $maxReturnable = max(0, $received - ($alreadyReturned[$item->product_uid] ?? 0));

                        if ($item->kuantitas > $maxReturnable) {
                            throw ValidationException::withMessages([
                                'items' => ["Kuantitas retur untuk salah satu produk melebihi yang dapat diretur ({$maxReturnable})."],
                            ]);
                        }
                    }
                }
            }

            foreach ($return->items as $item) {
                $product = $products->get($item->product_uid);
                if ($product) {
                    $stokSebelum = $product->stok;
                    $stokSesudah = $stokSebelum - $item->kuantitas;

                    if ($stokSesudah < 0) {
                        throw ValidationException::withMessages([
                            'items' => ["Stok {$product->nama} tidak cukup untuk diretur. Sisa stok: {$stokSebelum}."],
                        ]);
                    }

                    $product->stok = $stokSesudah;
                    $product->save();

                    StockMovement::create([
                        'store_uid' => $request->user()->store_uid,
                        'product_uid' => $product->uid,
                        'tipe' => 'retur',
                        'kuantitas' => -$item->kuantitas,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $return->uid,
                        'referensi_tipe' => 'purchase_return',
                        'alasan' => 'Retur barang ke supplier: ' . $return->nomor_retur,
                        'user_uid' => $request->user()->uid,
                    ]);
                }
            }

            // 2. Log purchase return settlement for refund / credit
            $nomorTransaksi = 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
            
            if ($resolutionType === 'refund') {
                // Cash refund cannot exceed what was actually paid on the linked invoice.
                // Any remainder is recorded as a credit against the invoice so the books reconcile.
                $totalPaid = 0;
                if ($return->stock_receiving_uid) {
                    $totalPaid = (int) SupplierPayment::where('stock_receiving_uid', $return->stock_receiving_uid)
                        ->where('status', '!=', 'void')
                        ->sum('jumlah_bayar');
                }

                $cashRefund = min((int) $return->total_nominal, $totalPaid);
                $creditRemainder = (int) $return->total_nominal - $cashRefund;

                if ($cashRefund > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => $request->user()->store_uid,
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'refund',
                        'amount' => $cashRefund,
                        'cash_account_uid' => $validated['cash_account_uid'],
                        'nomor_transaksi' => $nomorTransaksi,
                        'status' => 'completed',
                    ]);
                }

                if ($creditRemainder > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => $request->user()->store_uid,
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditRemainder,
                        'target_receiving_uid' => $return->stock_receiving_uid,
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit') {
                // credit reduces outstanding invoice debt directly
                $receivingId = $validated['stock_receiving_uid'] ?? $return->stock_receiving_uid;
                
                PurchaseReturnSettlement::create([
                    'store_uid' => $request->user()->store_uid,
                    'purchase_return_uid' => $return->uid,
                    'resolution_type' => 'credit',
                    'amount' => $return->total_nominal,
                    'target_receiving_uid' => $receivingId,
                    'nomor_transaksi' => $nomorTransaksi,
                    'status' => 'completed',
                ]);
            } elseif ($resolutionType === 'credit_note') {
                // Adds supplier credit balance record
                SupplierCredit::create([
                    'store_uid' => $request->user()->store_uid,
                    'supplier_uid' => $return->supplier_uid,
                    'amount' => $return->total_nominal,
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Credit note dari retur {$return->nomor_retur}",
                ]);
            } elseif ($resolutionType === 'exchange') {
                // exchange: automatically creates a new GRN draft
                $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                while (StockReceiving::where('nomor_penerimaan', $exchNo)->exists()) {
                    $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                }

                $newReceiving = StockReceiving::create([
                    'store_uid' => $request->user()->store_uid,
                    'purchase_order_uid' => $return->stockReceiving?->purchase_order_uid ?? null,
                    'nomor_penerimaan' => $exchNo,
                    'supplier_uid' => $return->supplier_uid,
                    'supplier' => $return->supplier?->nama ?? '',
                    'nomor_faktur' => 'EXCH-' . $return->nomor_retur,
                    'tanggal_terima' => now()->toDateString(),
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Penerimaan tukar barang dari retur {$return->nomor_retur}",
                    'nilai_faktur' => $return->total_nominal,
                    'status_pembayaran' => 'paid', // exchange is paid by returned items
                    'status' => 'draft',
                    'user_uid' => $request->user()->uid,
                ]);

                foreach ($return->items as $item) {
                    $newReceiving->items()->create([
                        'product_uid' => $item->product_uid,
                        'kuantitas' => $item->kuantitas,
                        'harga_beli' => $item->harga_beli,
                    ]);
                }
            }

            // 3. Mark return status as completed, store resolution details
            $return->update([
                'status' => 'completed',
                'resolution_type' => $resolutionType,
                'catatan_penyelesaian' => $validated['catatan_penyelesaian'] ?? null,
                'stock_receiving_uid' => $validated['stock_receiving_uid'] ?? $return->stock_receiving_uid,
            ]);

            return $return;
        });

        ActivityLog::log(
            'finalize_purchase_return',
            "Purchase Return '{$return->nomor_retur}' was finalized.",
            $finalizedReturn,
            ['new' => $finalizedReturn->toArray()]
        );

        return $this->responseSuccess($finalizedReturn->load(['items.product', 'user', 'supplier']), 'Retur pembelian berhasil difinalisasi.');
    }

    public function returnableItems(string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::with(['items.product'])->find($stock_receiving_uid);
        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        // Sum returned quantities for this stock_receiving
        $returnedQuantities = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($stock_receiving_uid) {
            $query->where('stock_receiving_uid', $stock_receiving_uid)
                  ->where('status', 'completed');
        })
        ->groupBy('product_uid')
        ->select('product_uid', DB::raw('SUM(kuantitas) as total_returned'))
        ->pluck('total_returned', 'product_uid')
        ->toArray();

        $returnableItems = [];
        foreach ($receiving->items as $item) {
            $returned = $returnedQuantities[$item->product_uid] ?? 0;
            $sisa = max(0, $item->kuantitas - $returned);

            $returnableItems[] = [
                'product_uid' => $item->product_uid,
                'product' => $item->product,
                'kuantitas_diterima' => $item->kuantitas,
                'kuantitas_diretur' => $returned,
                'kuantitas_sisa' => $sisa,
                'harga_beli' => $item->harga_beli,
            ];
        }

        return $this->responseSuccess($returnableItems, 'Returnable items for receiving.');
    }

    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string',
            'stock_receiving_uid' => 'required_without:receiving_uid|string|exists:stock_receivings,uid',
            'receiving_uid' => 'required_without:stock_receiving_uid|string|exists:stock_receivings,uid',
        ]);

        $product = Product::where('barcode', $validated['barcode'])
            ->where('status', '!=', 'archived')
            ->first();
        if (!$product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $receivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'];
        
        $receivingItem = StockReceivingItem::where('stock_receiving_uid', $receivingId)
            ->where('product_uid', $product->uid)
            ->first();

        if (!$receivingItem) {
            return response()->json([
                'message' => 'Produk tidak terdaftar dalam penerimaan barang ini.'
            ], 422);
        }

        // Calculate returnable quantity
        $returnedQty = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($receivingId) {
            $query->where('stock_receiving_uid', $receivingId)
                  ->where('status', 'completed');
        })
        ->where('product_uid', $product->uid)
        ->sum('kuantitas');

        $sisa = max(0, $receivingItem->kuantitas - $returnedQty);

        return response()->json([
            'product' => [
                'uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'harga_beli' => $receivingItem->harga_beli,
            ],
            'kuantitas_diterima' => $receivingItem->kuantitas,
            'kuantitas_diretur' => $returnedQty,
            'kuantitas_sisa' => $sisa,
        ]);
    }

    public function updateItems(Request $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_uid' => 'required|exists:products,uid',
            'items.*.kuantitas' => 'required|numeric|min:1',
            'items.*.harga_beli' => 'required|integer|min:0',
            'items.*.alasan' => 'nullable|string|max:50',
        ]);

        $stockReceivingId = $return->stock_receiving_uid;

        if ($stockReceivingId) {
            $receiving = StockReceiving::with('items')->find($stockReceivingId);
            if (!$receiving) {
                return response()->json(['message' => 'Penerimaan barang tidak ditemukan.'], 404);
            }
            if ($receiving->status !== 'completed') {
                return response()->json(['message' => 'Tidak dapat melakukan retur pada penerimaan barang yang belum selesai.'], 422);
            }

            // Sum already returned quantities for this stock_receiving, excluding this return
            $returnedQuantities = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($stockReceivingId, $purchase_return_uid) {
                $query->where('stock_receiving_uid', $stockReceivingId)
                      ->where('status', 'completed')
                      ->where('uid', '!=', $purchase_return_uid);
            })
            ->groupBy('product_uid')
            ->select('product_uid', DB::raw('SUM(kuantitas) as total_returned'))
            ->pluck('total_returned', 'product_uid')
            ->toArray();

            foreach ($validated['items'] as $itemData) {
                $rcvItem = $receiving->items->where('product_uid', $itemData['product_uid'])->first();
                if (!$rcvItem) {
                    return response()->json([
                        'message' => "Produk ID {$itemData['product_uid']} tidak terdaftar dalam penerimaan barang ini."
                    ], 422);
                }

                $alreadyReturned = $returnedQuantities[$itemData['product_uid']] ?? 0;
                $maxReturnable = max(0, $rcvItem->kuantitas - $alreadyReturned);

                if ($itemData['kuantitas'] > $maxReturnable) {
                    return response()->json([
                        'message' => "Kuantitas retur untuk produk {$rcvItem->product->nama} ({$itemData['kuantitas']}) melebihi kuantitas yang dapat diretur ({$maxReturnable})."
                    ], 422);
                }
            }
        }

        $updatedReturn = DB::transaction(function () use ($validated, $return) {
            $totalNominal = 0;
            foreach ($validated['items'] as $itemData) {
                $totalNominal += $itemData['kuantitas'] * $itemData['harga_beli'];
            }

            $return->update([
                'total_nominal' => $totalNominal,
            ]);

            $return->items()->delete();

            foreach ($validated['items'] as $itemData) {
                $return->items()->create([
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'alasan' => $itemData['alasan'] ?? null,
                ]);
            }

            return $return->load(['items.product', 'user', 'supplier', 'stockReceiving']);
        });

        ActivityLog::log(
            'update_purchase_return_items',
            "Items for Purchase Return '{$return->nomor_retur}' were updated.",
            $updatedReturn,
            ['new' => $updatedReturn->toArray()]
        );

        return $this->responseSuccess($updatedReturn, 'Item retur pembelian berhasil diperbarui.');
    }

    private function generateNomorRetur(): string
    {
        do {
            $number = 'PRT-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (PurchaseReturn::where('nomor_retur', $number)->exists());

        return $number;
    }
}
