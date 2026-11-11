<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\ProductStore;
use App\Models\SaleItem;
use App\Models\Store;
use App\Models\StoreRemittance;
use App\Models\StoreRemittanceItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class StoreRemittanceService
{
    public function getUnsettled(string $storeUid): array
    {
        $items = SaleItem::withoutGlobalScope('store')
            ->where('store_uid', $storeUid)
            ->where('is_konsinyasi_internal', true)
            ->where('remittance_status', 'unsettled')
            ->with(['sale:uid,nomor_transaksi,created_at', 'product:uid,nama,barcode'])
            ->orderBy('created_at', 'asc')
            ->get();

        $totalOmzet = 0;
        $totalWajibSetor = 0;

        foreach ($items as $item) {
            $totalOmzet += (float) $item->subtotal;
            $pasok = (float) ($item->harga_pasok ?: 0) * (float) $item->kuantitas;
            $totalWajibSetor += $pasok;
        }

        $totalFeeKomisi = max(0, $totalOmzet - $totalWajibSetor);

        return [
            'total_omzet' => $totalOmzet,
            'total_fee_komisi' => $totalFeeKomisi,
            'total_wajib_setor' => $totalWajibSetor,
            'items_count' => $items->count(),
            'items' => $items,
        ];
    }

    public function getUnsettledItems(string $storeUid, array $filters = []): mixed
    {
        $query = SaleItem::withoutGlobalScope('store')
            ->where('store_uid', $storeUid)
            ->where('is_konsinyasi_internal', true)
            ->where('remittance_status', 'unsettled')
            ->with(['sale:uid,nomor_transaksi,created_at', 'product:uid,nama,barcode'])
            ->orderBy('created_at', 'asc');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('nama_produk', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($pq) use ($search) {
                      $pq->where('barcode', 'like', "%{$search}%")
                        ->orWhere('nama', 'like', "%{$search}%");
                  })
                  ->orWhereHas('sale', function ($sq) use ($search) {
                      $sq->where('nomor_transaksi', 'like', "%{$search}%");
                  });
            });
        }

        if (! empty($filters['all'])) {
            return $query->get();
        }

        $perPage = isset($filters['per_page']) ? (int) $filters['per_page'] : 20;
        return $query->paginate($perPage);
    }

    public function getConsignmentStock(string $storeUid, bool $isCentral, array $filters = []): mixed
    {
        $query = ProductStore::withoutGlobalScope('store')
            ->where('is_konsinyasi_internal', true)
            ->with([
                'product:uid,nama,barcode,satuan,merek,status,category_uid',
                'product.category:uid,nama',
                'store:uid,nama,is_central',
            ])
            ->orderBy('updated_at', 'desc');

        if (! $isCentral) {
            $query->where('store_uid', $storeUid);
        } elseif (! empty($filters['store_uid'])) {
            $query->where('store_uid', $filters['store_uid']);
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->whereHas('product', function ($pq) use ($search) {
                $pq->where('barcode', 'like', "%{$search}%")
                  ->orWhere('nama', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['all'])) {
            return $query->get();
        }

        $perPage = isset($filters['per_page']) ? (int) $filters['per_page'] : 20;
        return $query->paginate($perPage);
    }

    public function index(array $filters, string $storeUid, bool $isCentral): LengthAwarePaginator
    {
        $query = StoreRemittance::withoutGlobalScope('store')
            ->with([
                'store:uid,nama,is_central',
                'destinationStore:uid,nama,is_central',
                'user:uid,name,username',
                'verifiedByUser:uid,name,username',
                'sourceCashAccount:uid,nama,nomor_rekening',
                'destinationCashAccount:uid,nama,nomor_rekening',
            ]);

        if (! $isCentral) {
            $query->where('store_uid', $storeUid);
        } elseif (! empty($filters['store_uid'])) {
            $query->where('store_uid', $filters['store_uid']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['start_date'])) {
            $query->whereDate('created_at', '>=', $filters['start_date']);
        }

        if (! empty($filters['end_date'])) {
            $query->whereDate('created_at', '<=', $filters['end_date']);
        }

        $perPage = (int) ($filters['per_page'] ?? 15);

        return $query->orderBy('created_at', 'desc')->paginate($perPage);
    }

    public function show(string $uid): StoreRemittance
    {
        return StoreRemittance::withoutGlobalScope('store')
            ->with([
                'store',
                'destinationStore',
                'user',
                'verifiedByUser',
                'sourceCashAccount',
                'destinationCashAccount',
                'items.saleItem.sale',
                'items.saleItem.product',
            ])
            ->findOrFail($uid);
    }

    public function create(array $validated, ?UploadedFile $buktiFile, string $userUid, string $storeUid): StoreRemittance
    {
        $branchStore = Store::findOrFail($storeUid);
        if ($branchStore->is_central) {
            throw ValidationException::withMessages([
                'store_uid' => ['Toko Pusat tidak dapat membuat setoran ke pusat.'],
            ]);
        }

        $centralStore = Store::where('is_central', true)->first();
        if (! $centralStore) {
            throw ValidationException::withMessages([
                'store_uid_dest' => ['Toko Pusat belum ditentukan dalam sistem.'],
            ]);
        }

        if (! empty($validated['cash_account_source_uid'])) {
            $sourceAccount = CashAccount::withoutGlobalScope('store')
                ->where('store_uid', $storeUid)
                ->findOrFail($validated['cash_account_source_uid']);
        } else {
            $sourceAccount = $this->resolveMainCashAccount($storeUid, 'cabang');
        }

        if (! empty($validated['cash_account_dest_uid'])) {
            $destAccount = CashAccount::withoutGlobalScope('store')
                ->where('store_uid', $centralStore->uid)
                ->findOrFail($validated['cash_account_dest_uid']);
        } else {
            $destAccount = $this->resolveMainCashAccount($centralStore->uid, 'pusat');
        }

        return DB::transaction(function () use ($validated, $buktiFile, $userUid, $branchStore, $centralStore, $sourceAccount, $destAccount) {
            $selectedItemUids = $validated['sale_item_uids'] ?? null;

            $itemsQuery = SaleItem::withoutGlobalScope('store')
                ->where('store_uid', $branchStore->uid)
                ->where('is_konsinyasi_internal', true)
                ->where('remittance_status', 'unsettled');

            if (! empty($selectedItemUids)) {
                $itemsQuery->whereIn('uid', $selectedItemUids);
            }

            $unsettledItems = $itemsQuery->lockForUpdate()->get();

            if (! empty($selectedItemUids) && $unsettledItems->count() !== count(array_unique($selectedItemUids))) {
                throw ValidationException::withMessages([
                    'sale_item_uids' => ['Sebagian atau seluruh item transaksi yang dipilih tidak valid, bukan barang konsinyasi, atau sudah diajukan setoran.'],
                ]);
            }

            if ($unsettledItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Tidak ada transaksi penjualan konsinyasi yang belum disetor.'],
                ]);
            }

            $totalOmzet = 0;
            $totalWajibSetor = 0;

            foreach ($unsettledItems as $item) {
                $totalOmzet += (float) $item->subtotal;
                $pasok = (float) ($item->harga_pasok ?: 0) * (float) $item->kuantitas;
                $totalWajibSetor += $pasok;
            }

            $totalFeeKomisi = max(0, $totalOmzet - $totalWajibSetor);

            // Opsi 1: Nominal disetor wajib sama persis dengan total wajib setor dari item yang dipilih
            if (isset($validated['nominal_disetor']) && (float) $validated['nominal_disetor'] > 0) {
                if (abs((float) $validated['nominal_disetor'] - $totalWajibSetor) > 0.01) {
                    throw ValidationException::withMessages([
                        'nominal_disetor' => [
                            'Nominal yang disetor (Rp ' . number_format((float) $validated['nominal_disetor'], 0, ',', '.')
                            . ') harus sama dengan total wajib setor dari item yang dipilih (Rp '
                            . number_format($totalWajibSetor, 0, ',', '.') . ').',
                        ],
                    ]);
                }
                $nominalDisetor = (float) $validated['nominal_disetor'];
            } else {
                $nominalDisetor = $totalWajibSetor;
            }

            $buktiUrl = null;
            if ($buktiFile && $buktiFile->isValid()) {
                $path = $buktiFile->store('remittances', 'public');
                $buktiUrl = Storage::disk('public')->url($path);
            }

            $remittance = StoreRemittance::create([
                'nomor_remittance' => $this->generateNomorRemittance(),
                'store_uid' => $branchStore->uid,
                'store_uid_dest' => $centralStore->uid,
                'user_uid' => $userUid,
                'cash_account_source_uid' => $sourceAccount->uid,
                'cash_account_dest_uid' => $destAccount->uid,
                'total_omzet' => $totalOmzet,
                'total_fee_komisi' => $totalFeeKomisi,
                'total_wajib_setor' => $totalWajibSetor,
                'nominal_disetor' => $nominalDisetor,
                'bukti_transfer_url' => $buktiUrl,
                'status' => 'pending',
                'catatan' => $validated['catatan'] ?? null,
            ]);

            foreach ($unsettledItems as $item) {
                $pasok = (float) ($item->harga_pasok ?: 0) * (float) $item->kuantitas;
                $komisi = max(0, (float) $item->subtotal - $pasok);

                StoreRemittanceItem::create([
                    'store_remittance_uid' => $remittance->uid,
                    'sale_item_uid' => $item->uid,
                    'nominal_pasok' => $pasok,
                    'nominal_komisi' => $komisi,
                ]);

                $item->update([
                    'remittance_status' => 'pending_remittance',
                    'store_remittance_uid' => $remittance->uid,
                ]);
            }

            ActivityLog::log(
                'create_store_remittance',
                "Pengajuan setoran toko {$remittance->nomor_remittance} sebesar Rp " . number_format($nominalDisetor, 0, ',', '.') . " dibuat.",
                $remittance
            );

            return $remittance->load(['items', 'store', 'destinationStore']);
        });
    }

    public function verify(StoreRemittance $remittance, string $verifiedBy): StoreRemittance
    {
        if ($remittance->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ["Setoran tidak dapat diverifikasi (status: {$remittance->status}). Hanya setoran berstatus pending yang dapat diverifikasi."],
            ]);
        }

        return DB::transaction(function () use ($remittance, $verifiedBy) {
            $remittance->update([
                'status' => 'verified',
                'verified_by' => $verifiedBy,
                'verified_at' => now(),
            ]);

            SaleItem::withoutGlobalScope('store')
                ->where('store_remittance_uid', $remittance->uid)
                ->update(['remittance_status' => 'remitted']);

            $nominal = (int) round((float) $remittance->nominal_disetor);

            // Outflow dari kas cabang
            CashLedger::create([
                'store_uid' => $remittance->store_uid,
                'cash_account_uid' => $remittance->cash_account_source_uid,
                'store_remittance_uid' => $remittance->uid,
                'amount' => -$nominal,
                'tipe' => 'transfer',
                'kategori' => 'remittance',
                'user_uid' => $verifiedBy,
            ]);

            // Inflow ke bank/kas pusat
            CashLedger::create([
                'store_uid' => $remittance->store_uid_dest,
                'cash_account_uid' => $remittance->cash_account_dest_uid,
                'store_remittance_uid' => $remittance->uid,
                'amount' => $nominal,
                'tipe' => 'transfer',
                'kategori' => 'remittance',
                'user_uid' => $verifiedBy,
            ]);

            // Post General Ledger
            app(LedgerPostingService::class)->post($remittance);

            ActivityLog::log(
                'verify_store_remittance',
                "Setoran toko {$remittance->nomor_remittance} telah diverifikasi oleh Pusat.",
                $remittance
            );

            return $remittance->fresh(['store', 'destinationStore', 'verifiedByUser']);
        });
    }

    public function reject(StoreRemittance $remittance, string $alasan, string $rejectedBy): StoreRemittance
    {
        if ($remittance->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ["Setoran tidak dapat ditolak (status: {$remittance->status}). Hanya setoran berstatus pending yang dapat ditolak."],
            ]);
        }

        return DB::transaction(function () use ($remittance, $alasan, $rejectedBy) {
            $remittance->update([
                'status' => 'rejected',
                'alasan_penolakan' => $alasan,
                'verified_by' => $rejectedBy,
                'verified_at' => now(),
            ]);

            SaleItem::withoutGlobalScope('store')
                ->where('store_remittance_uid', $remittance->uid)
                ->update([
                    'remittance_status' => 'unsettled',
                    'store_remittance_uid' => null,
                ]);

            ActivityLog::log(
                'reject_store_remittance',
                "Setoran toko {$remittance->nomor_remittance} ditolak oleh Pusat. Alasan: {$alasan}",
                $remittance
            );

            return $remittance->fresh(['store', 'destinationStore', 'verifiedByUser']);
        });
    }

    public function resolveMainCashAccount(string $storeUid, string $storeRole = 'cabang'): CashAccount
    {
        $settingUid = AppSetting::withoutGlobalScope('store')
            ->where('store_uid', $storeUid)
            ->where('key', AppSetting::CASH_ACCOUNT_MAIN_UID)
            ->value('value');

        if ($settingUid) {
            $account = CashAccount::withoutGlobalScope('store')
                ->where('store_uid', $storeUid)
                ->where('uid', $settingUid)
                ->first();
            if ($account) {
                return $account;
            }
        }

        // Fallback: search cash account with tipe 'cash' or name containing 'Kas Utama'
        $account = CashAccount::withoutGlobalScope('store')
            ->where('store_uid', $storeUid)
            ->where(function ($q) {
                $q->where('tipe', 'cash')
                  ->orWhere('nama', 'like', '%Kas Utama%');
            })
            ->first();

        if ($account) {
            return $account;
        }

        $field = $storeRole === 'pusat' ? 'cash_account_dest_uid' : 'cash_account_source_uid';
        $label = $storeRole === 'pusat' ? 'toko pusat' : 'toko cabang';
        throw ValidationException::withMessages([
            $field => ["Akun Kas Utama untuk {$label} belum diatur dalam pengaturan."],
        ]);
    }

    private function generateNomorRemittance(): string
    {
        $prefix = 'REM-' . date('Ymd') . '-';
        $last = StoreRemittance::withoutGlobalScope('store')
            ->where('nomor_remittance', 'like', $prefix . '%')
            ->orderBy('nomor_remittance', 'desc')
            ->value('nomor_remittance');

        $seq = $last ? (int) substr($last, -4) + 1 : 1;
        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
