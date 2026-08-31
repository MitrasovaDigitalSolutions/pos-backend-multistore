<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashDrawerSession;
use App\Models\ConsignmentPayment;
use App\Models\ConsignmentReceiving;
use App\Models\ConsignmentReceivingItem;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConsignmentService
{
    /**
     * Buat draft penerimaan konsinyasi (KSG). Belum ada mutasi stok / GL.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_uid' => ['nullable', 'string', 'exists:suppliers,uid'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'tanggal_terima' => ['nullable', 'date'],
            'tanggal_jatuh_tempo' => ['required', 'date'],
            'catatan' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.update_harga_jual' => ['nullable', 'boolean'],
            'items.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'items.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);

        $supplierUid = $validated['supplier_uid'] ?? null;
        $supplier = $validated['supplier'] ?? ($supplierUid ? Supplier::find($supplierUid)?->nama : null);

        if (! $supplierUid && ! $supplier) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => ['supplier_uid' => ['Supplier wajib diisi.']],
            ], 422);
        }

        $receiving = DB::transaction(function () use ($validated, $request, $supplierUid, $supplier) {
            $receiving = ConsignmentReceiving::create([
                'store_uid' => StoreContext::uid(),
                'user_uid' => $request->user()->uid,
                'nomor_konsinyasi' => $this->generateNomorKonsinyasi(),
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                'tanggal_jatuh_tempo' => $validated['tanggal_jatuh_tempo'],
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'draft',
            ]);

            $now = now();
            $rows = collect($validated['items'])->map(fn ($itemData) => [
                'uid' => (string) Str::uuid(),
                'consignment_receiving_uid' => $receiving->uid,
                'product_uid' => $itemData['product_uid'],
                'kuantitas' => $itemData['kuantitas'],
                'harga_beli' => $itemData['harga_beli'],
                'qty_terjual' => 0,
                'qty_diretur' => 0,
                'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                'margin_baru' => $itemData['margin_baru'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            $receiving->items()->insert($rows);

            return $receiving->load('items.product');
        });

        ActivityLog::log(
            'create_consignment_draft',
            "Draft konsinyasi '{$receiving->nomor_konsinyasi}' dibuat.",
            $receiving,
            ['new' => $receiving->toArray()]
        );

        return response()->json([
            'data' => $receiving,
            'message' => 'Penerimaan konsinyasi berhasil disimpan (draft).',
            'status' => 'success',
        ], 201);
    }

    public function update(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        $receiving = ConsignmentReceiving::find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status !== 'draft') {
            return response()->json(['message' => 'Konsinyasi yang sudah diproses tidak dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'supplier_uid' => ['nullable', 'string', 'exists:suppliers,uid'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'tanggal_terima' => ['nullable', 'date'],
            'tanggal_jatuh_tempo' => ['required', 'date'],
            'catatan' => ['nullable', 'string'],
            'items' => ['nullable', 'array'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.update_harga_jual' => ['nullable', 'boolean'],
            'items.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'items.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);

        $updated = DB::transaction(function () use ($validated, $receiving) {
            $supplierUid = $validated['supplier_uid'] ?? $receiving->supplier_uid;
            $supplier = $validated['supplier'] ?? ($supplierUid ? Supplier::find($supplierUid)?->nama : $receiving->supplier);

            $receiving->update([
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'tanggal_terima' => $validated['tanggal_terima'] ?? $receiving->tanggal_terima,
                'tanggal_jatuh_tempo' => $validated['tanggal_jatuh_tempo'],
                'catatan' => $validated['catatan'] ?? $receiving->catatan,
            ]);

            if (array_key_exists('items', $validated) && $validated['items'] !== null) {
                $receiving->items()->delete();
                $now = now();
                $rows = collect($validated['items'])->map(fn ($itemData) => [
                    'uid' => (string) Str::uuid(),
                    'consignment_receiving_uid' => $receiving->uid,
                    'product_uid' => $itemData['product_uid'],
                    'kuantitas' => $itemData['kuantitas'],
                    'harga_beli' => $itemData['harga_beli'],
                    'qty_terjual' => 0,
                    'qty_diretur' => 0,
                    'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                    'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                    'margin_baru' => $itemData['margin_baru'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                $receiving->items()->insert($rows);
            }

            return $receiving->fresh(['items.product']);
        });

        ActivityLog::log(
            'update_consignment_draft',
            "Draft konsinyasi '{$receiving->nomor_konsinyasi}' diperbarui.",
            $updated,
            ['new' => $updated->toArray()]
        );

        return $this->responseSuccess($updated, 'Penerimaan konsinyasi berhasil diperbarui.');
    }

    public function destroy(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        $receiving = ConsignmentReceiving::find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status !== 'draft') {
            return response()->json(['message' => 'Konsinyasi yang sudah diproses tidak dapat dihapus.'], 422);
        }

        $nomor = $receiving->nomor_konsinyasi;
        $oldData = $receiving->toArray();

        DB::transaction(function () use ($receiving) {
            $receiving->items()->delete();
            $receiving->delete();
        });

        ActivityLog::log(
            'delete_consignment_draft',
            "Draft konsinyasi '{$nomor}' dihapus.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Draft konsinyasi berhasil dihapus.');
    }

    /**
     * Finalisasi: stok naik + update harga beli/jual + StockMovement (consignment_in).
     * TANPA jurnal GL (off-book). Block kalau produk masih punya sesi terbuka lain.
     */
    public function complete(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        $receiving = ConsignmentReceiving::find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'completed' || $receiving->status === 'closed') {
            return response()->json(['message' => 'Konsinyasi sudah diproses.'], 422);
        }

        if ($receiving->status === 'void') {
            return response()->json(['message' => 'Konsinyasi sudah dibatalkan.'], 422);
        }

        if ($receiving->items()->count() === 0) {
            return response()->json(['message' => 'Tidak dapat menyelesaikan konsinyasi tanpa item.'], 422);
        }

        if ($receiving->items()->sum('kuantitas') == 0) {
            return response()->json(['message' => 'Tidak dapat menyelesaikan konsinyasi dengan total kuantitas 0.'], 422);
        }

        $completed = DB::transaction(fn () => $this->finalizeLocked($receiving->uid, $request));

        ActivityLog::log(
            'finalize_consignment',
            "Konsinyasi '{$receiving->nomor_konsinyasi}' diselesaikan.",
            $completed,
            ['new' => $completed->toArray()]
        );

        return $this->responseSuccess($completed, 'Penerimaan konsinyasi berhasil diselesaikan.');
    }

    /**
     * Finalisasi dalam transaksi: status completed + stok naik + weighted avg + harga jual + StockMovement.
     * Wajib dipanggil di dalam DB::transaction (lockForUpdate). Melempar ValidationException bila gagal.
     */
    private function finalizeLocked(string $consignment_receiving_uid, Request $request): ConsignmentReceiving
    {
        $receiving = ConsignmentReceiving::whereKey($consignment_receiving_uid)->lockForUpdate()->first();

        if ($receiving->status === 'completed' || $receiving->status === 'closed') {
            throw ValidationException::withMessages([
                'status' => ['Konsinyasi sudah diproses.'],
            ]);
        }

        $storeUid = StoreContext::uid();

        // Block: produk dengan sesi terbuka lain (eksklusif titipan, satu sesi aktif per produk)
        $productUids = $receiving->items->pluck('product_uid')->unique()->toArray();
        $openItems = ConsignmentReceivingItem::query()
            ->whereIn('product_uid', $productUids)
            ->whereHas('receiving', fn ($q) => $q->where('store_uid', $storeUid)->where('status', 'completed'))
            ->whereRaw('(kuantitas - qty_terjual - qty_diretur) > 0')
            ->exists();

        if ($openItems) {
            throw ValidationException::withMessages([
                'items' => ['Produk sudah memiliki sesi konsinyasi terbuka. Tutup sesi sebelumnya terlebih dahulu.'],
            ]);
        }

        $receiving->update(['status' => 'completed']);

        $products = Product::whereIn('uid', $productUids)
            ->orderBy('uid')
            ->lockForUpdate()
            ->get()
            ->keyBy('uid');

        foreach ($receiving->items as $item) {
            $product = $products->get($item->product_uid);
            if (! $product || $product->is_jasa || $item->kuantitas <= 0) {
                continue;
            }

            $rec = $product->stockPriceRecord($storeUid);
            $stokSebelum = (float) $rec->stok;
            $stokSesudah = $stokSebelum + (float) $item->kuantitas;

            $rec->stok = $stokSesudah;
            $rec->harga_beli = (int) $item->harga_beli;

            // Weighted average cost
            $currentStock = (float) $rec->stok;
            $currentAvg = (int) ($rec->harga_beli_avg ?? 0);
            $incomingQty = (float) $item->kuantitas;
            $incomingPrice = (int) $item->harga_beli;

            if ($currentStock <= 0) {
                $rec->harga_beli_avg = $incomingPrice;
            } else {
                $totalValue = ($currentStock * $currentAvg) + ($incomingQty * $incomingPrice);
                $newStock = $currentStock + $incomingQty;
                $rec->harga_beli_avg = $newStock > 0 ? (int) round($totalValue / $newStock) : $incomingPrice;
            }

            // Penyesuaian harga jual (pola StockReceivingService::complete)
            $updateHargaJual = filter_var($item->update_harga_jual ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($updateHargaJual) {
                if (! empty($item->harga_jual_baru)) {
                    $rec->harga_jual = (int) $item->harga_jual_baru;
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

            $product->price_log_sumber = 'consignment';
            $product->price_log_referensi_uid = $receiving->uid;

            $rec->save();

            StockMovement::create([
                'store_uid' => $storeUid,
                'product_uid' => $product->uid,
                'tipe' => 'consignment_in',
                'kuantitas' => $item->kuantitas,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'referensi_uid' => $receiving->uid,
                'referensi_tipe' => 'consignment',
                'alasan' => 'Penerimaan barang konsinyasi '.$receiving->nomor_konsinyasi,
                'user_uid' => $request->user()->uid,
            ]);
        }

        return $receiving->fresh(['items.product']);
    }

    /**
     * Buat + finalisasi konsinyasi langsung (create + complete satu langkah).
     * Satu transaksi: kalau finalisasi gagal, draft ikut rollback (tidak ada draft tersisa).
     */
    public function storeAndComplete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_uid' => ['nullable', 'string', 'exists:suppliers,uid'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'tanggal_terima' => ['nullable', 'date'],
            'tanggal_jatuh_tempo' => ['required', 'date'],
            'catatan' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.update_harga_jual' => ['nullable', 'boolean'],
            'items.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'items.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);

        $supplierUid = $validated['supplier_uid'] ?? null;
        $supplier = $validated['supplier'] ?? ($supplierUid ? Supplier::find($supplierUid)?->nama : null);

        if (! $supplierUid && ! $supplier) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => ['supplier_uid' => ['Supplier wajib diisi.']],
            ], 422);
        }

        $completed = DB::transaction(function () use ($validated, $request, $supplierUid, $supplier) {
            $receiving = ConsignmentReceiving::create([
                'store_uid' => StoreContext::uid(),
                'user_uid' => $request->user()->uid,
                'nomor_konsinyasi' => $this->generateNomorKonsinyasi(),
                'supplier_uid' => $supplierUid,
                'supplier' => $supplier,
                'tanggal_terima' => $validated['tanggal_terima'] ?? now()->toDateString(),
                'tanggal_jatuh_tempo' => $validated['tanggal_jatuh_tempo'],
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'draft',
            ]);

            $now = now();
            $rows = collect($validated['items'])->map(fn ($itemData) => [
                'uid' => (string) Str::uuid(),
                'consignment_receiving_uid' => $receiving->uid,
                'product_uid' => $itemData['product_uid'],
                'kuantitas' => $itemData['kuantitas'],
                'harga_beli' => $itemData['harga_beli'],
                'qty_terjual' => 0,
                'qty_diretur' => 0,
                'update_harga_jual' => $itemData['update_harga_jual'] ?? false,
                'harga_jual_baru' => $itemData['harga_jual_baru'] ?? null,
                'margin_baru' => $itemData['margin_baru'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            $receiving->items()->insert($rows);

            return $this->finalizeLocked($receiving->uid, $request);
        });

        ActivityLog::log(
            'finalize_consignment',
            "Konsinyasi '{$completed->nomor_konsinyasi}' diterima langsung (create + complete).",
            $completed,
            ['new' => $completed->toArray()]
        );

        return response()->json([
            'data' => $completed,
            'message' => 'Penerimaan konsinyasi berhasil diselesaikan.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Void receiving: balik stok, blokir kalau sudah ada payment (payment tidak bisa di-void).
     */
    public function void(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        $receiving = ConsignmentReceiving::find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'void') {
            return response()->json(['message' => 'Konsinyasi sudah dibatalkan.'], 422);
        }

        if ($receiving->status !== 'completed') {
            return response()->json(['message' => 'Hanya konsinyasi selesai yang dapat dibatalkan.'], 422);
        }

        if ($receiving->payments()->where('status', '!=', 'void')->exists()) {
            return response()->json([
                'message' => 'Tidak dapat membatalkan konsinyasi yang sudah memiliki pembayaran.',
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

            foreach ($receiving->items as $item) {
                if ($item->qty_terjual > 0 || $item->kuantitas <= 0) {
                    continue; // hanya void sesi yang belum terjual sama sekali
                }
                $product = $products->get($item->product_uid);
                if (! $product || $product->is_jasa) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $stokSesudah = $stokSebelum - (float) $item->kuantitas;

                $rec->stok = $stokSesudah;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => 'consignment_void',
                    'kuantitas' => -(float) $item->kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $receiving->uid,
                    'referensi_tipe' => 'consignment',
                    'alasan' => 'Pembatalan konsinyasi '.$receiving->nomor_konsinyasi,
                    'user_uid' => $userUid,
                ]);
            }

            $receiving->update([
                'status' => 'void',
                'voided_at' => now(),
            ]);
        });

        ActivityLog::log(
            'void_consignment',
            "Konsinyasi '{$receiving->nomor_konsinyasi}' dibatalkan.",
            $receiving,
            ['consignment_receiving_uid' => $receiving->uid]
        );

        return $this->responseSuccess($receiving, 'Konsinyasi berhasil dibatalkan.');
    }

    /**
     * KSP: satu endpoint yang melakukan retur otomatis semua sisa titipan,
     * lalu membayar hutang, lalu menutup sesi (closed). Void payment diblokir.
     */
    public function createPayment(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        $receiving = ConsignmentReceiving::find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        if ($receiving->status === 'closed') {
            return response()->json(['message' => 'Konsinyasi sudah ditutup.'], 422);
        }

        if ($receiving->status !== 'completed') {
            return response()->json(['message' => 'Konsinyasi belum selesai (belum bisa dibayar).'], 422);
        }

        $validated = $request->validate([
            'jumlah_bayar' => ['required', 'integer', 'min:0'],
            'cash_account_uid' => ['required', 'string', 'exists:cash_accounts,uid'],
            'tanggal_bayar' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string'],
        ]);

        $account = CashAccount::find($validated['cash_account_uid']);

        if ($account && $account->tipe === 'register') {
            $hasOpenSession = CashDrawerSession::where('user_uid', $request->user()->uid)
                ->where('status', 'open')
                ->exists();
            if (! $hasOpenSession) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas Kasir membutuhkan sesi kasir yang aktif. Buka kasir terlebih dahulu atau pilih akun kas lain.'],
                ]);
            }
        }

        $sisaHutang = $receiving->sisa_hutang;

        if ($validated['jumlah_bayar'] > $sisaHutang) {
            throw ValidationException::withMessages([
                'jumlah_bayar' => ["Jumlah pembayaran (Rp {$validated['jumlah_bayar']}) melebihi sisa hutang (Rp {$sisaHutang})."],
            ]);
        }

        $payment = DB::transaction(function () use ($receiving, $validated, $request) {
            $account = CashAccount::where('uid', $validated['cash_account_uid'])->lockForUpdate()->firstOrFail();

            if ($account->saldo < $validated['jumlah_bayar']) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk pembayaran ini.'],
                ]);
            }

            $receiving = ConsignmentReceiving::whereKey($receiving->uid)->lockForUpdate()->first();

            if ($receiving->status !== 'completed') {
                throw ValidationException::withMessages([
                    'status' => ['Konsinyasi sudah ditutup atau tidak valid untuk pembayaran.'],
                ]);
            }

            $storeUid = StoreContext::uid();

            // 1. Auto-return semua sisa titipan (tanpa GL)
            $productUids = $receiving->items->pluck('product_uid')->unique()->toArray();
            $products = Product::whereIn('uid', $productUids)
                ->orderBy('uid')
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            foreach ($receiving->items as $item) {
                $sisa = (float) $item->kuantitas - (float) $item->qty_terjual - (float) $item->qty_diretur;
                if ($sisa <= 0) {
                    continue;
                }

                $product = $products->get($item->product_uid);
                if (! $product || $product->is_jasa) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $stokSesudah = max(0, $stokSebelum - $sisa);

                $rec->stok = $stokSesudah;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => 'consignment_return',
                    'kuantitas' => -$sisa,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $receiving->uid,
                    'referensi_tipe' => 'consignment',
                    'alasan' => 'Retur sisa konsinyasi (penutupan) '.$receiving->nomor_konsinyasi,
                    'user_uid' => $request->user()->uid,
                ]);

                $item->increment('qty_diretur', $sisa);
            }

            // 2. Bayar hutang
            $metodePembayaran = $account->tipe === 'register' ? 'cash' : 'transfer';

            $payment = ConsignmentPayment::create([
                'store_uid' => $storeUid,
                'user_uid' => $request->user()->uid,
                'nomor_pembayaran' => $this->generateNomorPembayaran(),
                'consignment_receiving_uid' => $receiving->uid,
                'jumlah_bayar' => $validated['jumlah_bayar'],
                'cash_account_uid' => $validated['cash_account_uid'],
                'metode_pembayaran' => $metodePembayaran,
                'tanggal_bayar' => $validated['tanggal_bayar'] ?? now()->toDateString(),
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'completed',
            ]);

            // 3. Tutup sesi jika lunas + sisa 0 (auto-return menjamin sisa = 0)
            $receiving->refresh();
            if ($receiving->sisa_hutang <= 0 && $receiving->sisa_titipan <= 0) {
                $receiving->update(['status' => 'closed']);
            }

            return $payment->load('receiving');
        });

        ActivityLog::log(
            'create_consignment_payment',
            "Pembayaran konsinyasi Rp {$payment->jumlah_bayar} untuk '{$receiving->nomor_konsinyasi}' dicatat.",
            $payment,
            ['new' => $payment->toArray()]
        );

        return $this->responseSuccess($payment, 'Pembayaran konsinyasi berhasil. Sisa barang titipan telah dikembalikan.');
    }

    /**
     * Saran harga jual (pola StockReceivingController::comparePrices).
     */
    public function comparePrices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.kuantitas' => ['nullable', 'numeric', 'min:0'],
        ]);

        $results = [];

        $productUids = array_column($validated['items'], 'product_uid');
        $products = Product::whereIn('uid', $productUids)->get()->keyBy('uid');

        foreach ($validated['items'] as $itemData) {
            $product = $products->get($itemData['product_uid']);
            if (! $product) {
                continue;
            }

            $rec = $product->stockPriceRecord(StoreContext::uid());
            $hargaBeliLama = (int) $rec->harga_beli;
            $hargaBeliBaru = (int) $itemData['harga_beli'];
            $hargaJualLama = (int) $rec->harga_jual;
            $marginLama = (float) $rec->margin;
            $stokLama = (float) $rec->stok;
            $qty = (float) ($itemData['kuantitas'] ?? 0);

            // Weighted avg: (stok × harga_lama + qty × harga_baru) / (stok + qty).
            // Fallback simple avg saat qty 0 (belum tahu jumlah masuk).
            $hargaBeliAvg = $qty > 0
                ? (int) round(($stokLama * $hargaBeliLama + $qty * $hargaBeliBaru) / ($stokLama + $qty))
                : (int) round(($hargaBeliLama + $hargaBeliBaru) / 2);

            if ($marginLama > 0) {
                $hargaJualSaran = (int) round($hargaBeliBaru * (1 + $marginLama / 100));
                $hargaJualSaranAvg = (int) round($hargaBeliAvg * (1 + $marginLama / 100));
            } else {
                $hargaJualSaran = $hargaJualLama;
                $hargaJualSaranAvg = $hargaJualLama;
            }

            $results[] = [
                'product_uid' => $product->uid,
                'nama' => $product->nama,
                'harga_beli_lama' => $hargaBeliLama,
                'harga_beli_baru' => $hargaBeliBaru,
                'harga_jual_lama' => $hargaJualLama,
                'margin_lama' => $marginLama,
                'harga_jual_saran' => $hargaJualSaran,
                'selisih_harga_beli' => $hargaBeliBaru - $hargaBeliLama,
                'perlu_alert' => $hargaBeliBaru !== $hargaBeliLama,
                'harga_beli_avg' => $hargaBeliAvg,
                'harga_jual_saran_avg' => $hargaJualSaranAvg,
            ];
        }

        return response()->json(['data' => $results]);
    }

    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string',
        ]);

        $product = Product::where('barcode', $validated['barcode'])
            ->where('status', '!=', 'archived')
            ->first();

        if (! $product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $rec = $product->stockPriceRecord(StoreContext::uid());

        return response()->json([
            'data' => [
                'product_uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'harga_beli' => (int) $rec->harga_beli,
                'harga_jual' => (int) $rec->harga_jual,
                'margin' => (float) $rec->margin,
            ],
        ]);
    }

    public function returnableItems(string $consignment_receiving_uid): JsonResponse
    {
        $receiving = ConsignmentReceiving::with('items.product')->find($consignment_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        $items = $receiving->items
            ->map(function ($item) {
                return [
                    'uid' => $item->uid,
                    'product_uid' => $item->product_uid,
                    'nama' => $item->product?->nama,
                    'kuantitas' => (float) $item->kuantitas,
                    'qty_terjual' => (float) $item->qty_terjual,
                    'qty_diretur' => (float) $item->qty_diretur,
                    'sisa' => $item->sisa,
                    'harga_beli' => (int) $item->harga_beli,
                ];
            })
            ->values();

        return response()->json(['data' => $items]);
    }

    private function generateNomorKonsinyasi(): string
    {
        do {
            $number = 'KSG-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (ConsignmentReceiving::withoutGlobalScopes()->where('nomor_konsinyasi', $number)->exists());

        return $number;
    }

    private function generateNomorPembayaran(): string
    {
        do {
            $number = 'KSP-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (ConsignmentPayment::withoutGlobalScopes()->where('nomor_pembayaran', $number)->exists());

        return $number;
    }

    private function responseSuccess($data = null, string $message = 'Operation successful.', int $code = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'message' => $message,
            'status' => 'success',
        ], $code);
    }

    private function responsePaginated($data): JsonResponse
    {
        return response()->json([
            'data' => $data->items(),
            'meta' => [
                'current_page' => $data->currentPage(),
                'last_page' => $data->lastPage(),
                'per_page' => $data->perPage(),
                'total' => $data->total(),
            ],
        ]);
    }
}
