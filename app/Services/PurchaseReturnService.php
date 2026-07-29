<?php

namespace App\Services;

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
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseReturnService
{
    /**
     * Create a draft purchase return.
     *
     * @param  array  $validated  Validated request data.
     * @param  \Illuminate\Http\Request  $request
     */
    public function createReturn(array $validated, Request $request): JsonResponse
    {
        $stockReceivingId = $validated['receiving_uid'] ?? null;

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
                'store_uid' => StoreContext::uid(),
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

        return response()->json([
            'data' => $return,
            'message' => 'Draft retur pembelian berhasil disimpan.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Bulk create and finalize purchase returns in one transaction.
     *
     * @param  array  $validated  Validated request data.
     * @param  \Illuminate\Http\Request  $request
     */
    public function bulkCreateReturns(array $validated, Request $request): JsonResponse
    {
        $stockReceivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'] ?? null;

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
                'store_uid' => StoreContext::uid(),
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

            $storeUid = StoreContext::uid();

            foreach ($return->items as $item) {
                $product = $products->get($item->product_uid);
                if ($product) {
                    $rec = $product->stockPriceRecord($storeUid);
                    $stokSebelum = (float) $rec->stok;
                    $stokSesudah = $stokSebelum - $item->kuantitas;

                    if ($stokSesudah < 0) {
                        throw ValidationException::withMessages([
                            'items' => ["Stok {$product->nama} tidak cukup untuk diretur. Sisa stok: {$stokSebelum}."],
                        ]);
                    }

                    $rec->stok = $stokSesudah;
                    $rec->save();

                    StockMovement::create([
                        'store_uid' => $storeUid,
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
                        'store_uid' => StoreContext::uid(),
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
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditRemainder,
                        'target_receiving_uid' => $stockReceivingId,
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit') {
                // ponytail: min(return, sisa_hutang) → credit; sisanya → refund. Mirror of refund's split logic.
                $sisaHutang = (int) max(0, ($receiving->nilai_faktur ?? 0)
                    - PurchaseReturn::where('stock_receiving_uid', $stockReceivingId)
                        ->where('status', 'completed')->sum('total_nominal')
                    - (int) SupplierPayment::where('stock_receiving_uid', $stockReceivingId)
                        ->where('status', '!=', 'void')->sum('jumlah_bayar')
                    + (int) PurchaseReturnSettlement::whereHas('purchaseReturn', fn ($q) =>
                        $q->where('stock_receiving_uid', $stockReceivingId))
                        ->where('resolution_type', 'refund')->where('status', '!=', 'void')->sum('amount'));

                $creditAmount = min((int) $return->total_nominal, $sisaHutang);
                $refundAmount = (int) $return->total_nominal - $creditAmount;

                if ($creditAmount > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditAmount,
                        'target_receiving_uid' => $stockReceivingId,
                        'nomor_transaksi' => $nomorTransaksi,
                        'status' => 'completed',
                    ]);
                }

                if ($refundAmount > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'refund',
                        'amount' => $refundAmount,
                        'cash_account_uid' => $validated['cash_account_uid'],
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit_note') {
                SupplierCredit::create([
                    'store_uid' => StoreContext::uid(),
                    'supplier_uid' => $return->supplier_uid,
                    'amount' => $return->total_nominal,
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Credit note dari retur {$return->nomor_retur}",
                ]);
            } elseif ($resolutionType === 'exchange') {
                $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                while (StockReceiving::withoutGlobalScopes()->where('nomor_penerimaan', $exchNo)->exists()) {
                    $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                }

                $newReceiving = StockReceiving::create([
                    'store_uid' => StoreContext::uid(),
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

        return response()->json([
            'data' => $finalizedReturn->load(['items.product', 'user', 'supplier']),
            'message' => 'Retur pembelian berhasil dibuat dan diselesaikan.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Finalize a draft purchase return (settle refund/credit, move stock, etc).
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $purchase_return_uid
     */
    public function finalizeReturn(Request $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::with('items')->find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($return);

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat difinalisasi.'], 422);
        }

        $validated = $request->validate([
            'impact_type' => 'required_without:resolution_type|string|in:refund,credit,credit_note,exchange',
            'resolution_type' => 'required_without:impact_type|string|in:refund,credit,credit_note,exchange',
            'cash_account_uid' => 'required_if:impact_type,refund|required_if:resolution_type,refund|nullable|string|exists:cash_accounts,uid',
            'receiving_uid' => 'required_if:impact_type,credit|nullable|string|exists:stock_receivings,uid',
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

            $storeUid = StoreContext::uid();

            foreach ($return->items as $item) {
                $product = $products->get($item->product_uid);
                if ($product) {
                    $rec = $product->stockPriceRecord($storeUid);
                    $stokSebelum = (float) $rec->stok;
                    $stokSesudah = $stokSebelum - $item->kuantitas;

                    if ($stokSesudah < 0) {
                        throw ValidationException::withMessages([
                            'items' => ["Stok {$product->nama} tidak cukup untuk diretur. Sisa stok: {$stokSebelum}."],
                        ]);
                    }

                    $rec->stok = $stokSesudah;
                    $rec->save();

                    StockMovement::create([
                        'store_uid' => $storeUid,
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
                        'store_uid' => StoreContext::uid(),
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
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditRemainder,
                        'target_receiving_uid' => $return->stock_receiving_uid,
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit') {
                // ponytail: min(return, sisa_hutang) → credit; sisanya → refund. Mirror of refund's split logic.
                $receivingId = $validated['stock_receiving_uid'] ?? $return->stock_receiving_uid;

                $receiving = StockReceiving::find($receivingId);
                $sisaHutang = $receiving ? (int) $receiving->sisa_hutang : 0;

                $creditAmount = min((int) $return->total_nominal, $sisaHutang);
                $refundAmount = (int) $return->total_nominal - $creditAmount;

                if ($creditAmount > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'credit',
                        'amount' => $creditAmount,
                        'target_receiving_uid' => $receivingId,
                        'nomor_transaksi' => $nomorTransaksi,
                        'status' => 'completed',
                    ]);
                }

                if ($refundAmount > 0) {
                    PurchaseReturnSettlement::create([
                        'store_uid' => StoreContext::uid(),
                        'purchase_return_uid' => $return->uid,
                        'resolution_type' => 'refund',
                        'amount' => $refundAmount,
                        'cash_account_uid' => $validated['cash_account_uid'],
                        'nomor_transaksi' => 'TX-RET-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
                        'status' => 'completed',
                    ]);
                }
            } elseif ($resolutionType === 'credit_note') {
                // Adds supplier credit balance record
                SupplierCredit::create([
                    'store_uid' => StoreContext::uid(),
                    'supplier_uid' => $return->supplier_uid,
                    'amount' => $return->total_nominal,
                    'catatan' => $validated['catatan_penyelesaian'] ?? "Credit note dari retur {$return->nomor_retur}",
                ]);
            } elseif ($resolutionType === 'exchange') {
                // exchange: automatically creates a new GRN draft
                $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                while (StockReceiving::withoutGlobalScopes()->where('nomor_penerimaan', $exchNo)->exists()) {
                    $exchNo = 'RCV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
                }

                $newReceiving = StockReceiving::create([
                    'store_uid' => StoreContext::uid(),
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
                'stock_receiving_uid' => $validated['receiving_uid'] ?? $return->stock_receiving_uid,
            ]);

            return $return;
        });

        ActivityLog::log(
            'finalize_purchase_return',
            "Purchase Return '{$return->nomor_retur}' was finalized.",
            $finalizedReturn,
            ['new' => $finalizedReturn->toArray()]
        );

        return response()->json([
            'data' => $finalizedReturn->load(['items.product', 'user', 'supplier']),
            'message' => 'Retur pembelian berhasil difinalisasi.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Update the items of a draft purchase return.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $purchase_return_uid
     */
    public function updateReturnItems(Request $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($return);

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

        return response()->json([
            'data' => $updatedReturn,
            'message' => 'Item retur pembelian berhasil diperbarui.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Delete a draft purchase return.
     *
     * @param  string  $purchase_return_uid
     */
    public function deleteReturn(string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($return);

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

        return response()->json([
            'data' => null,
            'message' => 'Draft retur pembelian berhasil dihapus.',
            'status' => 'success',
        ], 200);
    }

    /**
     * Generate a unique purchase return number.
     */
    private function generateNomorRetur(): string
    {
        do {
            $number = 'PRT-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (PurchaseReturn::withoutGlobalScopes()->where('nomor_retur', $number)->exists());

        return $number;
    }
}

