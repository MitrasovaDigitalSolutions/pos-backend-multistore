<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockTransferService
{
    /**
     * Create a draft transfer (no stock mutation yet).
     * StoreContext::uid() = source store (via X-Store-UID header).
     */
    public function create(array $validated): JsonResponse
    {
        $sourceUid = StoreContext::uid();
        $destUid = $validated['store_uid_destination'];

        $source = Store::where('uid', $sourceUid)->where('is_active', true)->firstOrFail();
        $dest = Store::where('uid', $destUid)->where('is_active', true)->firstOrFail();

        if ($sourceUid === $destUid) {
            throw ValidationException::withMessages([
                'store_uid_destination' => ['Toko tujuan tidak boleh sama dengan toko asal.'],
            ]);
        }

        /* 
        // ponytail: removed restriction, allow branch-to-branch transfers
        if (!$sourceStore->is_central && !$destinationStore->is_central) {
            throw ValidationException::withMessages([
                'destination_store_uid' => ['Mutasi stok hanya dapat dilakukan antara Pusat dan Cabang.'],
            ]);
        }
        */

        $transfer = DB::transaction(function () use ($validated, $sourceUid, $destUid) {
            $transfer = StockTransfer::create([
                'store_uid_source' => $sourceUid,
                'store_uid_destination' => $destUid,
                'nomor_transfer' => $this->generateNomorTransfer(),
                'status' => 'draft',
                'user_uid_source' => auth()->id(),
                'catatan' => $validated['catatan'] ?? null,
            ]);

            foreach ($validated['items'] as $item) {
                $product = Product::where('uid', $item['product_uid'])->first();
                if (!$product || $product->is_jasa) {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$item['product_uid']} tidak valid atau merupakan jasa."],
                    ]);
                }

                $recTransfer = $product->stockPriceRecord(StoreContext::uid());
                $transfer->items()->create([
                    'product_uid' => $item['product_uid'],
                    'kuantitas' => $item['kuantitas'],
                    'harga_beli_avg' => $recTransfer->harga_beli_avg ?? $recTransfer->harga_beli ?? 0,
                ]);
            }

            return $transfer->load('items.product');
        });

        ActivityLog::log('create_stock_transfer', "Transfer stok {$transfer->nomor_transfer} dibuat (draft).", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Transfer stok berhasil dibuat (draft). Lakukan finalize untuk mengirim.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Finalize: Pusat commits the OUT — decrement source stock, create transfer_out movements.
     * StoreContext::uid() = source store.
     */
    public function finalize(StockTransfer $transfer): JsonResponse
    {
        if ($transfer->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat difinalize (status: {$transfer->status})."],
            ]);
        }

        $sourceUid = StoreContext::uid();
        if ($transfer->store_uid_source !== $sourceUid) {
            abort(403, 'Anda tidak memiliki akses ke toko asal transfer ini.');
        }

        $transfer = DB::transaction(function () use ($transfer, $sourceUid) {
            $transfer->load('items');

            foreach ($transfer->items as $item) {
                $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
                if (!$product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($sourceUid);
                $stokSebelum = (float) $rec->stok;
                $kuantitas = (float) $item->kuantitas;

                if ($stokSebelum < $kuantitas) {
                    throw ValidationException::withMessages([
                        'items' => ["Stok tidak cukup untuk {$product->nama}. Tersedia: {$stokSebelum}, diminta: {$kuantitas}."],
                    ]);
                }

                $stokSesudah = $stokSebelum - $kuantitas;
                $rec->stok = $stokSesudah;
                $rec->save();

                $item->update([
                    'stok_sebelum_source' => $stokSebelum,
                    'stok_sesudah_source' => $stokSesudah,
                ]);

                StockMovement::create([
                    'store_uid' => $sourceUid,
                    'product_uid' => $product->uid,
                    'tipe' => 'transfer_out',
                    'kuantitas' => -$kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $transfer->uid,
                    'referensi_tipe' => 'stock_transfer',
                    'alasan' => "Transfer OUT {$transfer->nomor_transfer}",
                    'user_uid' => auth()->id(),
                ]);
            }

            $transfer->update([
                'status' => 'in_transit',
                'tanggal_kirim' => now(),
            ]);

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('finalize_stock_transfer', "Transfer stok {$transfer->nomor_transfer} dikirim (in_transit).", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Transfer stok berhasil dikirim. Menunggu konfirmasi toko tujuan.',
            'status' => 'success',
        ]);
    }

    /**
     * Receive: destination confirms IN — increment destination stock by ACTUAL received qty, create transfer_in movements.
     * StoreContext::uid() = destination store (user at destination sends X-Store-UID=destination).
     * Body opsional: items: [{ product_uid, kuantitas_diterima?, keterangan? }]. Default kuantitas_diterima = kuantitas.
     * Gap (kuantitas - diterima) = discrepancy (barang hilang/rusak di jalan), tercatat di item, tidak auto-return.
     */
    public function receiveItem(StockTransfer $transfer, \App\Models\StockTransferItem $item, array $data): JsonResponse
    {
        if (!in_array($transfer->status, ['in_transit', 'partially_received'])) {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat diterima (status: {$transfer->status})."],
            ]);
        }

        $destUid = StoreContext::uid();
        if ($transfer->store_uid_destination !== $destUid) {
            abort(403, 'Anda tidak memiliki akses ke toko tujuan transfer ini.');
        }

        if ($item->stock_transfer_uid !== $transfer->uid) {
            throw ValidationException::withMessages([
                'item' => ['Item bukan milik transfer ini.'],
            ]);
        }

        if ($item->status !== null) {
            throw ValidationException::withMessages([
                'item' => ['Item sudah diproses.'],
            ]);
        }

        $transfer = DB::transaction(function () use ($transfer, $item, $destUid, $data) {
            $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
            
            if (!$product || $product->is_jasa) {
                // For consistency with auto-close logic, mark is_jasa as received immediately
                $item->update([
                    'status' => 'received',
                    'kuantitas_diterima' => $item->kuantitas,
                ]);
            } else {
                $status = $data['status'];
                $keterangan = $data['keterangan'] ?? null;
                $jenisSelisih = $data['jenis_selisih'] ?? null;
                
                if ($status === 'rejected') {
                    if (!in_array($jenisSelisih, ['salah_input', 'rusak', 'hilang'])) {
                        throw ValidationException::withMessages([
                            "jenis_selisih" => ['Jenis selisih wajib diisi (salah_input, rusak, hilang) jika status rejected.'],
                        ]);
                    }

                    $item->update([
                        'status' => 'rejected',
                        'jenis_selisih' => $jenisSelisih,
                        'kuantitas_diterima' => 0,
                        'keterangan' => $keterangan,
                    ]);
                    
                    if ($jenisSelisih === 'salah_input') {
                        $sourceRec = $product->storeRecordOrCreate($transfer->store_uid_source);
                        $stokSebelumSource = (float) $sourceRec->stok;
                        $stokSesudahSource = $stokSebelumSource + (float) $item->kuantitas;
                        
                        $sourceRec->stok = $stokSesudahSource;
                        $sourceRec->save();
                        
                        StockMovement::create([
                            'store_uid' => $transfer->store_uid_source,
                            'product_uid' => $product->uid,
                            'tipe' => 'transfer_out',
                            'kuantitas' => (float) $item->kuantitas, // positive for restitution
                            'stok_sebelum' => $stokSebelumSource,
                            'stok_sesudah' => $stokSesudahSource,
                            'referensi_uid' => $transfer->uid,
                            'referensi_tipe' => 'stock_transfer',
                            'alasan' => "Koreksi salah input mutasi {$transfer->nomor_transfer}",
                            'user_uid' => auth()->id(),
                        ]);
                    }
                } else {
                    // Accepted / 'received'
                    $diterima = isset($data['kuantitas_diterima'])
                        ? (float) $data['kuantitas_diterima']
                        : (float) $item->kuantitas;
                    $diterima = max($diterima, 0);

                    // Seed pivot tujuan dari harga store asal
                    $sourceRec = $product->storeRecord($transfer->store_uid_source);
                    $rec = $product->storeRecordOrCreate($destUid);
                    if ($sourceRec) {
                        $rec->harga_beli_avg = $sourceRec->harga_beli_avg;
                        $rec->harga_jual = $sourceRec->harga_jual;
                        $rec->harga_beli = $sourceRec->harga_beli;
                        $rec->margin = $sourceRec->margin;
                    }
                    
                    $stokSebelum = (float) $rec->stok;
                    $stokSesudah = $stokSebelum + $diterima;

                    $rec->stok = $stokSesudah;
                    $rec->save();

                    $item->update([
                        'status' => 'received',
                        'kuantitas_diterima' => $diterima,
                        'keterangan' => $keterangan,
                        'stok_sebelum_dest' => $stokSebelum,
                        'stok_sesudah_dest' => $stokSesudah,
                    ]);

                    StockMovement::create([
                        'store_uid' => $destUid,
                        'product_uid' => $product->uid,
                        'tipe' => 'transfer_in',
                        'kuantitas' => $diterima,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $transfer->uid,
                        'referensi_tipe' => 'stock_transfer',
                        'alasan' => "Transfer IN {$transfer->nomor_transfer}",
                        'user_uid' => auth()->id(),
                    ]);
                }
            }

            // Check if all items are processed
            $transfer->load('items');
            $allProcessed = $transfer->items->every(fn($i) => in_array($i->status, ['received', 'rejected']));
            if ($allProcessed) {
                $hasShortfall = $transfer->items->contains(fn($i) => (float) $i->kuantitas_diterima < (float) $i->kuantitas);
                $transfer->status = $hasShortfall ? 'return_pending' : 'received';
                if (!$hasShortfall) {
                    $transfer->tanggal_terima = now();
                    $transfer->user_uid_destination = auth()->id();
                }
                $transfer->save();
            } else {
                $transfer->status = 'partially_received';
                $transfer->save();
            }

            return $transfer->fresh()->load('items.product');
        });

        if ($item->status === 'rejected') {
            ActivityLog::log('reject_stock_transfer_items', "Item mutasi {$transfer->nomor_transfer} ditolak.", $transfer);
        } else {
            ActivityLog::log('receive_stock_transfer', "Item mutasi {$transfer->nomor_transfer} diterima.", $transfer, ['new' => $transfer->toArray()]);
        }

        return response()->json([
            'data' => $transfer,
            'message' => 'Item berhasil diproses.',
            'status' => 'success',
        ]);
    }

    public function returnItem(StockTransfer $transfer, \App\Models\StockTransferItem $item, array $data): JsonResponse
    {
        if ($transfer->status !== 'return_pending') {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat divalidasi return (status: {$transfer->status})."],
            ]);
        }

        $sourceUid = StoreContext::uid();
        if ($transfer->store_uid_source !== $sourceUid) {
            abort(403, 'Anda tidak memiliki akses ke toko asal transfer ini.');
        }

        if ($item->stock_transfer_uid !== $transfer->uid) {
            throw ValidationException::withMessages([
                'item' => ['Item bukan milik transfer ini.'],
            ]);
        }

        if ((float)$item->kuantitas_diterima >= (float)$item->kuantitas) {
            throw ValidationException::withMessages([
                'item' => ['Item ini tidak memiliki selisih kuantitas untuk direturn.'],
            ]);
        }

        if ($item->return_validated_at !== null) {
            throw ValidationException::withMessages([
                'item' => ['Item sudah divalidasi.'],
            ]);
        }

        $maksReturn = (float)$item->kuantitas - (float)$item->kuantitas_diterima;
        $kuantitasReturn = isset($data['kuantitas_return']) ? (float)$data['kuantitas_return'] : $maksReturn;
        $kuantitasReturn = max(0, min($kuantitasReturn, $maksReturn));

        $transfer = DB::transaction(function () use ($transfer, $item, $kuantitasReturn) {
            $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
            
            if ($product && !$product->is_jasa) {
                $sourceRec = $product->storeRecord($transfer->store_uid_source);
                if ($sourceRec) {
                    $stokSebelum = (float)$sourceRec->stok;
                    $stokSesudah = $stokSebelum + $kuantitasReturn;
                    
                    $sourceRec->stok = $stokSesudah;
                    $sourceRec->save();

                    StockMovement::create([
                        'store_uid' => $transfer->store_uid_source,
                        'product_uid' => $product->uid,
                        'tipe' => 'transfer_in',
                        'kuantitas' => $kuantitasReturn,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $transfer->uid,
                        'referensi_tipe' => 'stock_transfer',
                        'alasan' => "Return mutasi {$transfer->nomor_transfer}",
                        'user_uid' => auth()->id(),
                    ]);
                }
            }

            $item->update([
                'kuantitas_return' => $kuantitasReturn,
                'return_validated_at' => now(),
            ]);

            $transfer->load('items');
            $allValidated = $transfer->items
                ->filter(fn($i) => (float)$i->kuantitas_diterima < (float)$i->kuantitas)
                ->every(fn($i) => $i->return_validated_at !== null);

            if ($allValidated) {
                $transfer->status = 'received';
                $transfer->tanggal_terima = now();
                $transfer->user_uid_destination = auth()->id();
                $transfer->save();
            }

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('validate_stock_transfer_return', "Return mutasi {$transfer->nomor_transfer} divalidasi (item {$item->product_uid}).", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Return berhasil divalidasi.',
            'status' => 'success',
        ]);
    }

    /**
     * Cancel: only if in_transit (before received). Restores source stock.
     * StoreContext::uid() = source store.
     */
    public function cancel(StockTransfer $transfer, ?string $alasan = null): JsonResponse
    {
        if ($transfer->status !== 'in_transit') {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat dibatalkan (status: {$transfer->status}). Hanya transfer in_transit yang dapat dibatalkan."],
            ]);
        }

        $transfer->load('items');
        if ($transfer->items->contains(fn($i) => $i->status !== null)) {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat dibatalkan karena sudah ada item yang diproses."],
            ]);
        }

        $sourceUid = StoreContext::uid();
        if ($transfer->store_uid_source !== $sourceUid) {
            abort(403, 'Anda tidak memiliki akses ke toko asal transfer ini.');
        }

        $transfer = DB::transaction(function () use ($transfer, $sourceUid, $alasan) {
            $transfer->load('items');

            foreach ($transfer->items as $item) {
                $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
                if (!$product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($sourceUid);
                $stokSebelum = (float) $rec->stok;
                $kuantitas = (float) $item->kuantitas;
                $stokSesudah = $stokSebelum + $kuantitas;

                $rec->stok = $stokSesudah;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $sourceUid,
                    'product_uid' => $product->uid,
                    'tipe' => 'transfer_out',
                    'kuantitas' => $kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $transfer->uid,
                    'referensi_tipe' => 'stock_transfer',
                    'alasan' => "Pembatalan transfer {$transfer->nomor_transfer}" . ($alasan ? ": {$alasan}" : ''),
                    'user_uid' => auth()->id(),
                ]);
            }

            $transfer->update(['status' => 'cancelled']);

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('cancel_stock_transfer', "Transfer stok {$transfer->nomor_transfer} dibatalkan.", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Transfer stok berhasil dibatalkan. Stok asal telah dikembalikan.',
            'status' => 'success',
        ]);
    }

    private function generateNomorTransfer(): string
    {
        do {
            $number = 'TRF-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (StockTransfer::where('nomor_transfer', $number)->exists());

        return $number;
    }
}