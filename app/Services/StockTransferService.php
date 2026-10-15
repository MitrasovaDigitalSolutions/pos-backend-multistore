<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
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
                'tipe_transfer' => $validated['tipe_transfer'] ?? 'reguler',
                'status' => 'draft',
                'status_penerimaan' => 'pending',
                'user_uid_source' => Auth::id() ?? '',
                'catatan' => $validated['catatan'] ?? null,
            ]);

            $this->createItemRows($transfer, $validated['items']);

            return $transfer->load('items.product');
        });

        ActivityLog::log('create_stock_transfer', "Transfer stok {$transfer->nomor_transfer} dibuat (draft).", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Transfer stok berhasil dibuat (draft). Lakukan finalize untuk mengirim.',
            'status' => 'success',
        ], 201);
    }

    public function update(StockTransfer $transfer, array $validated): JsonResponse
    {
        if ($transfer->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat diedit (status: {$transfer->status}). Hanya transfer draft yang dapat diedit."],
            ]);
        }

        $sourceUid = StoreContext::uid();
        if ($transfer->store_uid_source !== $sourceUid) {
            abort(403, 'Anda tidak memiliki akses ke toko asal transfer ini.');
        }

        $destUid = $validated['store_uid_destination'];
        if ($sourceUid === $destUid) {
            throw ValidationException::withMessages([
                'store_uid_destination' => ['Toko tujuan tidak boleh sama dengan toko asal.'],
            ]);
        }

        $transfer = DB::transaction(function () use ($transfer, $validated, $destUid) {
            $updateData = [
                'store_uid_destination' => $destUid,
                'catatan' => $validated['catatan'] ?? null,
            ];
            if (isset($validated['tipe_transfer'])) {
                $updateData['tipe_transfer'] = $validated['tipe_transfer'];
            }
            $transfer->update($updateData);
            $transfer->items()->delete();
            $this->createItemRows($transfer, $validated['items']);

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('update_stock_transfer', "Transfer stok {$transfer->nomor_transfer} diperbarui (draft).", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Transfer draft berhasil diperbarui.',
            'status' => 'success',
        ]);
    }

    private function createItemRows(StockTransfer $transfer, array $items): void
    {
        $productUids = array_column($items, 'product_uid');
        $products = Product::with('productStores')->whereIn('uid', $productUids)->get()->keyBy('uid');

        foreach ($items as $item) {
            $product = $products->get($item['product_uid']);
            if (! $product || $product->is_jasa) {
                throw ValidationException::withMessages([
                    'items' => ["Produk {$item['product_uid']} tidak valid atau merupakan jasa."],
                ]);
            }

            $recTransfer = $product->stockPriceRecord(StoreContext::uid());
            $isKonsinyasiInternal = $transfer->tipe_transfer === 'konsinyasi_internal';
            
            $tipeKomisi = $item['tipe_komisi'] ?? 'percentage';
            $nilaiKomisi = isset($item['nilai_komisi']) ? (float) $item['nilai_komisi'] : 0.0;

            if ($isKonsinyasiInternal) {
                // Harga Dasar Pusat (harga jual master / patokan awal pusat)
                $hargaDasarPusat = (float) ($recTransfer->harga_jual ?? $product->harga_jual ?? $product->harga ?? 0);

                // Hitung nominal komisi cabang
                if ($tipeKomisi === 'fixed') {
                    $komisiNominal = max(0, $nilaiKomisi);
                } else {
                    $komisiNominal = max(0, ($nilaiKomisi / 100.0) * $hargaDasarPusat);
                }

                $commissionMode = AppSetting::getValue(AppSetting::CONSIGNMENT_COMMISSION_MODE, 'cut_revenue');

                if ($commissionMode === 'markup_price') {
                    // Mode Markup: Banderol cabang naik, Wajib Setor = Harga Dasar Pusat
                    $defaultHargaJualCabang = (int) round($hargaDasarPusat + $komisiNominal);
                    $defaultHargaBeliCabang = (int) round($hargaDasarPusat);
                } else {
                    // Mode Cut Revenue (default): Banderol cabang tetap, Wajib Setor = Harga Dasar - Komisi
                    $defaultHargaJualCabang = (int) round($hargaDasarPusat);
                    $defaultHargaBeliCabang = (int) max(0, round($hargaDasarPusat - $komisiNominal));
                }

                // Jika user menginput eksplisit harga_beli_cabang / harga_jual_cabang, prioritaskan input eksplisit
                $hargaBeliCabang = $item['harga_beli_cabang'] ?? $item['harga_pasok_pusat'] ?? null;
                if ($hargaBeliCabang === null && isset($item['harga_jual_pusat']) && ! isset($item['harga_jual_cabang'])) {
                    $hargaBeliCabang = $item['harga_jual_pusat'];
                }
                $hargaPasok = $hargaBeliCabang !== null ? (float) $hargaBeliCabang : $defaultHargaBeliCabang;

                $hargaJualCabang = $item['harga_jual_cabang'] ?? ($item['harga_jual_pusat'] ?? null);
                $hargaJual = $hargaJualCabang !== null ? (float) $hargaJualCabang : $defaultHargaJualCabang;
            } else {
                $hargaPasok = null;
                $hargaJual = null;
                $tipeKomisi = null;
                $nilaiKomisi = 0;
            }

            $transfer->items()->create([
                'product_uid' => $item['product_uid'],
                'kuantitas' => $item['kuantitas'],
                'harga_beli_avg' => $recTransfer->harga_beli_avg ?? $recTransfer->harga_beli ?? 0,
                'harga_pasok_pusat' => $hargaPasok,
                'harga_jual_pusat' => $hargaJual,
                'tipe_komisi' => $tipeKomisi,
                'nilai_komisi' => $nilaiKomisi,
            ]);
        }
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

            $productUids = $transfer->items->pluck('product_uid')->unique()->all();
            $products = Product::with('productStores')
                ->whereIn('uid', $productUids)
                ->lockForUpdate()
                ->get()
                ->keyBy('uid');

            foreach ($transfer->items as $item) {
                $product = $products->get($item->product_uid);
                if (! $product) {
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
                    'user_uid' => Auth::id() ?? '',
                ]);
            }

            $transfer->update([
                'status' => 'sent',
                'status_penerimaan' => 'pending',
                'tanggal_kirim' => now(),
            ]);

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('finalize_stock_transfer', "Transfer stok {$transfer->nomor_transfer} dikirim (sent).", $transfer, ['new' => $transfer->toArray()]);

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
    public function receiveItem(StockTransfer $transfer, StockTransferItem $item, array $data): JsonResponse
    {
        if (! in_array($transfer->status, ['sent'])) {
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

            if (! $product || $product->is_jasa) {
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
                    if (! in_array($jenisSelisih, ['salah_input', 'rusak', 'hilang'])) {
                        throw ValidationException::withMessages([
                            'jenis_selisih' => ['Jenis selisih wajib diisi (salah_input, rusak, hilang) jika status rejected.'],
                        ]);
                    }

                    $item->update([
                        'status' => 'rejected',
                        'jenis_selisih' => $jenisSelisih,
                        'kuantitas_diterima' => 0,
                        'keterangan' => $keterangan,
                    ]);
                } else {
                    // Accepted / 'received'
                    $diterima = isset($data['kuantitas_diterima'])
                        ? (float) $data['kuantitas_diterima']
                        : (float) $item->kuantitas;
                    $diterima = max($diterima, 0);

                    if ($diterima < (float) $item->kuantitas) {
                        if (! in_array($jenisSelisih, ['salah_input', 'rusak', 'hilang'])) {
                            throw ValidationException::withMessages([
                                'jenis_selisih' => ['Alasan selisih wajib diisi (salah_input, rusak, hilang) jika jumlah diterima kurang dari jumlah dikirim.'],
                            ]);
                        }
                    }

                    // HPP tujuan = weighted average: stok masuk dinilai harga_beli asal,
                    // stok lama tujuan dinilai harga_beli tujuan (mengikuti settingan HPP).
                    // harga_beli/harga_jual/margin tujuan TIDAK ditimpa — tiap toko
                    // memegang harganya sendiri.
                    $sourceRec = $product->storeRecord($transfer->store_uid_source);
                    $rec = $product->storeRecordOrCreate($destUid);

                    $stokSebelum = (float) $rec->stok;
                    // For stock that actually enters destination, cap at kuantitas. Excess is held for koreksi validation.
                    $masukDest = min($diterima, (float) $item->kuantitas);

                    if ($transfer->tipe_transfer === 'konsinyasi_internal') {
                        $rec->is_konsinyasi_internal = true;
                        $hargaPasok = (int) ($item->harga_pasok_pusat ?? $sourceRec?->harga_beli ?? $rec->harga_beli ?? 0);
                        $hargaJual = (int) ($item->harga_jual_pusat ?? $sourceRec?->harga_jual ?? $rec->harga_jual ?? 0);
                        if ($hargaPasok > 0) {
                            $rec->harga_beli = $hargaPasok;
                            $rec->harga_beli_avg = $hargaPasok;
                        }
                        if ($hargaJual > 0) {
                            $rec->harga_jual = $hargaJual;
                        }
                    } elseif ($sourceRec) {
                        $totalStok = $stokSebelum + $masukDest;
                        if ($totalStok > 0) {
                            $hargaTujuanLama = (float) ($rec->harga_beli ?? 0);
                            $rec->harga_beli_avg = (int) round(
                                (($stokSebelum * $hargaTujuanLama) + ($masukDest * (float) $sourceRec->harga_beli)) / $totalStok
                            );
                        }
                    }

                    $stokSesudah = $stokSebelum + $masukDest;

                    $rec->stok = $stokSesudah;
                    $rec->save();

                    $item->update([
                        'status' => 'received',
                        'jenis_selisih' => $jenisSelisih,
                        'kuantitas_diterima' => $diterima, // raw user input
                        'keterangan' => $keterangan,
                        'stok_sebelum_dest' => $stokSebelum,
                        'stok_sesudah_dest' => $stokSesudah,
                    ]);

                    StockMovement::create([
                        'store_uid' => $destUid,
                        'product_uid' => $product->uid,
                        'tipe' => 'transfer_in',
                        'kuantitas' => $masukDest,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'referensi_uid' => $transfer->uid,
                        'referensi_tipe' => 'stock_transfer',
                        'alasan' => "Transfer IN {$transfer->nomor_transfer}",
                        'user_uid' => Auth::id() ?? '',
                    ]);
                }
            }

            $transfer->load('items');
            $allProcessed = $transfer->items->every(fn ($i) => in_array($i->status, ['received', 'rejected']));
            if ($allProcessed) {
                $hasDiscrepancy = $transfer->items->contains(fn ($i) => (float) $i->kuantitas_diterima !== (float) $i->kuantitas);
                $allRejected = $transfer->items->every(fn ($i) => $i->status === 'rejected');
                if (! $hasDiscrepancy) {
                    // semua diterima penuh
                    $transfer->status = 'finished';
                    $transfer->status_penerimaan = 'received';
                    $transfer->tanggal_terima = now();
                    $transfer->user_uid_destination = Auth::id() ?? '';
                } elseif ($allRejected) {
                    $transfer->status = 'menunggu_validasi';
                    $transfer->status_penerimaan = 'rejected';
                } else {
                    $transfer->status = 'menunggu_validasi';
                    $transfer->status_penerimaan = 'partially_received';
                }
                $transfer->save();
            } else {
                // masih ada item belum diproses
                $transfer->status = 'sent';
                $transfer->status_penerimaan = 'pending';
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

    public function validateItem(StockTransfer $transfer, StockTransferItem $item, array $data): JsonResponse
    {
        if ($transfer->status !== 'menunggu_validasi') {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat divalidasi (status: {$transfer->status})."],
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

        if ($item->validated_at !== null) {
            throw ValidationException::withMessages([
                'item' => ['Item sudah divalidasi.'],
            ]);
        }

        $jenis = $data['jenis'] ?? 'retur';
        $setujui = (bool) ($data['setujui'] ?? true);

        $transfer = DB::transaction(function () use ($transfer, $item, $data, $jenis, $setujui) {
            $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
            $keterangan = $data['keterangan'] ?? $item->keterangan;

            if ($jenis === 'retur') {
                if ($setujui === false) {
                    $excessToDest = (float) $item->kuantitas - (float) $item->kuantitas_diterima;
                    if ($excessToDest > 0 && $product && ! $product->is_jasa) {
                        $destRec = $product->storeRecordOrCreate($transfer->store_uid_destination);
                        $stokSebelum = (float) $destRec->stok;
                        $stokSesudah = $stokSebelum + $excessToDest;

                        $destRec->stok = $stokSesudah;
                        $destRec->save();

                        StockMovement::create([
                            'store_uid' => $transfer->store_uid_destination,
                            'product_uid' => $product->uid,
                            'tipe' => 'transfer_in',
                            'kuantitas' => $excessToDest,
                            'stok_sebelum' => $stokSebelum,
                            'stok_sesudah' => $stokSesudah,
                            'referensi_uid' => $transfer->uid,
                            'referensi_tipe' => 'stock_transfer',
                            'alasan' => "Validasi retur ditolak — diterima penuh {$transfer->nomor_transfer}",
                            'user_uid' => Auth::id() ?? '',
                        ]);
                    }

                    $item->update([
                        'kuantitas_diterima' => $item->kuantitas,
                        'jenis_validasi' => 'retur',
                        'validated_at' => now(),
                        'keterangan' => $keterangan,
                    ]);
                } else {
                    $maksReturn = (float) $item->kuantitas - (float) $item->kuantitas_diterima;
                    $kuantitasReturn = isset($data['kuantitas_return']) ? (float) $data['kuantitas_return'] : $maksReturn;
                    $kuantitasReturn = max(0, min($kuantitasReturn, $maksReturn));

                    if ($product && ! $product->is_jasa) {
                        $sourceRec = $product->storeRecord($transfer->store_uid_source);
                        if ($sourceRec) {
                            $stokSebelum = (float) $sourceRec->stok;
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
                                'user_uid' => Auth::id() ?? '',
                            ]);
                        }

                        $loss = (float) $item->kuantitas - (float) $item->kuantitas_diterima - $kuantitasReturn;
                        if ($loss > 0) {
                            StockMovement::create([
                                'store_uid' => $transfer->store_uid_source,
                                'product_uid' => $product->uid,
                                'tipe' => 'transfer_loss',
                                'kuantitas' => -$loss,
                                'stok_sebelum' => (float) ($sourceRec->stok ?? 0),
                                'stok_sesudah' => (float) ($sourceRec->stok ?? 0),
                                'referensi_uid' => $transfer->uid,
                                'referensi_tipe' => 'stock_transfer',
                                'alasan' => "Loss selisih mutasi {$transfer->nomor_transfer}",
                                'user_uid' => Auth::id() ?? '',
                            ]);
                        }
                    }

                    $item->update([
                        'kuantitas_return' => $kuantitasReturn,
                        'jenis_validasi' => 'retur',
                        'validated_at' => now(),
                        'keterangan' => $keterangan,
                        'stok_sebelum_source' => $stokSebelum ?? $item->stok_sebelum_source,
                        'stok_sesudah_source' => $stokSesudah ?? $item->stok_sesudah_source,
                    ]);
                }
            } else {
                // jenis === 'koreksi'
                $excess = (float) $item->kuantitas_diterima - (float) $item->kuantitas;
                if ($setujui === true) {
                    if ($product && ! $product->is_jasa) {
                        $sourceRec = $product->storeRecordOrCreate($transfer->store_uid_source);
                        $sourceSebelum = (float) $sourceRec->stok;
                        $sourceSesudah = $sourceSebelum - $excess;
                        $sourceRec->stok = $sourceSesudah;
                        $sourceRec->save();

                        StockMovement::create([
                            'store_uid' => $transfer->store_uid_source,
                            'product_uid' => $product->uid,
                            'tipe' => 'transfer_out',
                            'kuantitas' => -$excess,
                            'stok_sebelum' => $sourceSebelum,
                            'stok_sesudah' => $sourceSesudah,
                            'referensi_uid' => $transfer->uid,
                            'referensi_tipe' => 'stock_transfer',
                            'alasan' => "Koreksi mutasi {$transfer->nomor_transfer}",
                            'user_uid' => Auth::id() ?? '',
                        ]);

                        $destRec = $product->storeRecordOrCreate($transfer->store_uid_destination);
                        $destSebelum = (float) $destRec->stok;
                        $destSesudah = $destSebelum + $excess;
                        $destRec->stok = $destSesudah;
                        $destRec->save();

                        StockMovement::create([
                            'store_uid' => $transfer->store_uid_destination,
                            'product_uid' => $product->uid,
                            'tipe' => 'transfer_in',
                            'kuantitas' => $excess,
                            'stok_sebelum' => $destSebelum,
                            'stok_sesudah' => $destSesudah,
                            'referensi_uid' => $transfer->uid,
                            'referensi_tipe' => 'stock_transfer',
                            'alasan' => "Koreksi mutasi {$transfer->nomor_transfer}",
                            'user_uid' => Auth::id() ?? '',
                        ]);
                    }

                    $item->update([
                        'kuantitas_koreksi' => $excess,
                        'jenis_validasi' => 'koreksi',
                        'validated_at' => now(),
                        'keterangan' => $keterangan,
                        'stok_sebelum_source' => $sourceSebelum ?? $item->stok_sebelum_source,
                        'stok_sesudah_source' => $sourceSesudah ?? $item->stok_sesudah_source,
                        'stok_sebelum_dest' => $destSebelum ?? $item->stok_sebelum_dest,
                        'stok_sesudah_dest' => $destSesudah ?? $item->stok_sesudah_dest,
                    ]);
                } else {
                    $item->update([
                        'kuantitas_diterima' => $item->kuantitas,
                        'jenis_validasi' => 'koreksi',
                        'validated_at' => now(),
                        'keterangan' => $keterangan,
                    ]);
                }
            }

            $transfer->load('items');
            $allValidated = $transfer->items
                ->filter(fn ($i) => (float) $i->kuantitas_diterima !== (float) $i->kuantitas)
                ->every(fn ($i) => $i->validated_at !== null);

            if ($allValidated) {
                $transfer->status = 'finished';
                $transfer->tanggal_terima = now();
                $transfer->user_uid_destination = Auth::id() ?? '';
                $transfer->save();
            }

            return $transfer->fresh()->load('items.product');
        });

        ActivityLog::log('validate_stock_transfer_return', "Validasi mutasi {$transfer->nomor_transfer} (item {$item->product_uid}) divalidasi.", $transfer, ['new' => $transfer->toArray()]);

        return response()->json([
            'data' => $transfer,
            'message' => 'Validasi berhasil diproses.',
            'status' => 'success',
        ]);
    }

    /**
     * Cancel: only if draft or sent (before received). Restores source stock.
     * StoreContext::uid() = source store.
     */
    public function cancel(StockTransfer $transfer, ?string $alasan = null): JsonResponse
    {
        if (! in_array($transfer->status, ['draft', 'sent'])) {
            throw ValidationException::withMessages([
                'status' => ["Transfer tidak dapat dibatalkan (status: {$transfer->status}). Hanya transfer draft atau sent yang dapat dibatalkan."],
            ]);
        }

        $transfer->load('items');
        if ($transfer->items->contains(fn ($i) => $i->status !== null)) {
            throw ValidationException::withMessages([
                'status' => ['Transfer tidak dapat dibatalkan karena sudah ada item yang diproses.'],
            ]);
        }

        $sourceUid = StoreContext::uid();
        if ($transfer->store_uid_source !== $sourceUid) {
            abort(403, 'Anda tidak memiliki akses ke toko asal transfer ini.');
        }

        // ponytail: only 'sent' transfers already decremented source stock at finalize;
        // cancelling a draft must not inflate stock that was never taken out.
        $wasSent = $transfer->status === 'sent';

        $transfer = DB::transaction(function () use ($transfer, $sourceUid, $alasan, $wasSent) {
            $transfer->load('items');

            $productUids = $wasSent ? $transfer->items->pluck('product_uid')->unique()->all() : [];
            $products = $productUids
                ? Product::with('productStores')->whereIn('uid', $productUids)->lockForUpdate()->get()->keyBy('uid')
                : collect();

            foreach ($transfer->items as $item) {
                if (! $wasSent) {
                    continue;
                }
                $product = $products->get($item->product_uid);
                if (! $product) {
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
                    'alasan' => "Pembatalan transfer {$transfer->nomor_transfer}".($alasan ? ": {$alasan}" : ''),
                    'user_uid' => Auth::id() ?? '',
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
            $number = 'TRF-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (StockTransfer::where('nomor_transfer', $number)->exists());

        return $number;
    }
}
