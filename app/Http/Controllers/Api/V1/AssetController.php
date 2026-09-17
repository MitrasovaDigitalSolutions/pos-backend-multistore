<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Asset::with(['category', 'cashAccount', 'offsetCoa', 'creator'])->withCount('penyusutan');

        if ($request->filled('asset_category_uid')) {
            $query->where('asset_category_uid', $request->asset_category_uid);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('sumber_perolehan')) {
            $query->where('sumber_perolehan', $request->sumber_perolehan);
        }
        if ($request->filled('date_start')) {
            $query->whereDate('tanggal_perolehan', '>=', $request->date_start);
        }
        if ($request->filled('date_end')) {
            $query->whereDate('tanggal_perolehan', '<=', $request->date_end);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                  ->orWhere('nomor_aset', 'like', "%{$search}%")
                  ->orWhere('kode_aset', 'like', "%{$search}%");
            });
        }

        $assets = $query->orderByDesc('tanggal_perolehan')->orderByDesc('created_at')->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($assets);
    }

    public function summary(): JsonResponse
    {
        $totalHargaPerolehan = (int) Asset::whereNotIn('status', ['dihapus', 'dijual'])->sum('harga_perolehan');
        $totalPenyusutan = (int) Asset::whereNotIn('status', ['dihapus', 'dijual'])->sum('total_penyusutan');
        $totalNilaiBuku = (int) Asset::whereNotIn('status', ['dihapus', 'dijual'])->sum('nilai_buku');
        $totalAktif = Asset::where('status', 'aktif')->count();
        $totalHabisSusut = Asset::where('status', 'habis_susut')->count();
        $totalDijual = Asset::where('status', 'dijual')->count();

        return response()->json([
            'data' => [
                'total_harga_perolehan' => $totalHargaPerolehan,
                'total_penyusutan' => $totalPenyusutan,
                'total_nilai_buku' => $totalNilaiBuku,
                'total_aset_aktif' => $totalAktif,
                'total_aset_habis_susut' => $totalHabisSusut,
                'total_aset_dijual' => $totalDijual,
            ],
        ]);
    }

    public function show(string $uid): JsonResponse
    {
        $asset = Asset::with([
            'category.coaAsset',
            'category.coaAkumulasiPenyusutan',
            'category.coaBebanPenyusutan',
            'cashAccount',
            'offsetCoa',
            'jualCashAccount',
            'jualOffsetCoa',
            'creator',
            'penyusutan.creator',
        ])->withCount('penyusutan')->find($uid);

        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $asset]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'asset_category_uid' => ['required', 'exists:asset_categories,uid'],
            'kode_aset' => ['nullable', 'string', 'max:100'],
            'tanggal_perolehan' => ['required', 'date'],
            'harga_perolehan' => ['required', 'integer', 'min:1'],
            'nilai_residu' => ['nullable', 'integer', 'min:0'],
            'sumber_perolehan' => ['required', 'in:kas,non_kas,existing'],
            'cash_account_uid' => ['required_if:sumber_perolehan,kas', 'nullable', 'exists:cash_accounts,uid'],
            'offset_coa_uid' => ['required_if:sumber_perolehan,non_kas', 'nullable', 'exists:chart_of_accounts,uid'],
            'akumulasi_penyusutan_awal' => ['nullable', 'integer', 'min:0'],
            'catatan' => ['nullable', 'string'],
        ]);

        $category = AssetCategory::findOrFail($validated['asset_category_uid']);

        if ($validated['sumber_perolehan'] === 'existing') {
            $quota = $category->getExistingQuota();
            $hargaPerolehan = (int) $validated['harga_perolehan'];
            $akumulasiAwal = (int) ($validated['akumulasi_penyusutan_awal'] ?? 0);
            $nilaiResidu = (int) ($validated['nilai_residu'] ?? 0);

            if ($hargaPerolehan > $quota['harga_perolehan_tersedia']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'harga_perolehan' => ["Harga perolehan melebihi kuota tersedia (Maks Rp " . number_format($quota['harga_perolehan_tersedia']) . ")."],
                ]);
            }

            if ($akumulasiAwal > $quota['akumulasi_penyusutan_tersedia']) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'akumulasi_penyusutan_awal' => ["Akumulasi penyusutan awal melebihi kuota tersedia (Maks Rp " . number_format($quota['akumulasi_penyusutan_tersedia']) . ")."],
                ]);
            }

            if ($akumulasiAwal > ($hargaPerolehan - $nilaiResidu)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'akumulasi_penyusutan_awal' => ["Akumulasi penyusutan awal tidak boleh melebihi (Harga Perolehan - Nilai Residu)."],
                ]);
            }
        }

        if ($validated['sumber_perolehan'] === 'kas') {
            $account = CashAccount::find($validated['cash_account_uid']);
            if ($account && $account->tipe === 'register') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk pembelian aset. Gunakan Kas Utama atau Bank.']
                ]);
            }
        }

        $asset = DB::transaction(function () use ($validated) {
            if ($validated['sumber_perolehan'] === 'kas') {
                $account = CashAccount::where('uid', $validated['cash_account_uid'])->lockForUpdate()->first();
                if ($account->saldo < $validated['harga_perolehan']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk pembelian aset ini.']
                    ]);
                }
            }

            $validated['nilai_residu'] = $validated['nilai_residu'] ?? 0;
            
            if ($validated['sumber_perolehan'] === 'existing') {
                $akumulasiAwal = (int) ($validated['akumulasi_penyusutan_awal'] ?? 0);
                $validated['total_penyusutan'] = $akumulasiAwal;
                $validated['nilai_buku'] = (int) $validated['harga_perolehan'] - $akumulasiAwal;
                $validated['status'] = ($validated['nilai_buku'] <= $validated['nilai_residu']) ? 'habis_susut' : 'aktif';
            } else {
                $validated['total_penyusutan'] = 0;
                $validated['nilai_buku'] = $validated['harga_perolehan'];
                $validated['status'] = 'aktif';
            }

            if (empty($validated['store_uid']) && \App\Support\StoreContext::uid()) {
                $validated['store_uid'] = \App\Support\StoreContext::uid();
            }

            $newAsset = Asset::create($validated);

            // Record cash ledger outflow if paid with cash
            if ($newAsset->sumber_perolehan === 'kas' && $newAsset->cash_account_uid) {
                $newAsset->cashLedger()->create([
                    'store_uid' => $newAsset->store_uid,
                    'cash_account_uid' => $newAsset->cash_account_uid,
                    'amount' => -$newAsset->harga_perolehan,
                    'tipe' => 'credit',
                    'kategori' => 'asset_purchase',
                ]);
            }

            ActivityLog::log(
                'create_asset',
                "Mencatat perolehan aset '{$newAsset->nama}' ({$newAsset->nomor_aset}) senilai Rp " . number_format($newAsset->harga_perolehan),
                $newAsset
            );

            return $newAsset;
        });

        return response()->json([
            'message' => 'Data aset berhasil dicatat.',
            'data' => $asset->load(['category', 'cashAccount', 'offsetCoa']),
        ], 201);
    }

    public function sell(Request $request, string $uid): JsonResponse
    {
        $asset = Asset::find($uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if (in_array($asset->status, ['dihapus', 'dijual'], true)) {
            return response()->json([
                'message' => "Aset dengan status '{$asset->status}' tidak dapat dijual.",
            ], 422);
        }

        $validated = $request->validate([
            'tanggal_jual' => ['required', 'date'],
            'nominal_jual' => ['required', 'integer', 'min:0'],
            'cash_account_uid' => ['required', 'exists:cash_accounts,uid'],
            'offset_coa_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'catatan' => ['nullable', 'string'],
        ]);

        $account = CashAccount::find($validated['cash_account_uid']);
        if ($account && $account->tipe === 'register') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk penerimaan penjualan aset. Gunakan Kas Utama atau Bank.']
            ]);
        }

        if ($account && $asset->store_uid && $account->store_uid && $account->store_uid !== $asset->store_uid) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cash_account_uid' => ['Akun kas harus berada pada toko yang sama dengan aset.']
            ]);
        }

        $nilaiBukuSaatJual = (int) $asset->nilai_buku;
        $nominalJual = (int) $validated['nominal_jual'];
        $selisih = $nominalJual - $nilaiBukuSaatJual;

        if ($selisih > 0) {
            if (empty($validated['offset_coa_uid'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'offset_coa_uid' => ['Akun penyeimbang untuk keuntungan penjualan aset wajib dipilih.']
                ]);
            }
            $coa = ChartOfAccount::find($validated['offset_coa_uid']);
            if (!in_array($coa->tipe, ['revenue', 'equity'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'offset_coa_uid' => ['Akun penyeimbang untuk keuntungan penjualan aset harus bertipe Pendapatan atau Ekuitas/Modal.']
                ]);
            }
        } elseif ($selisih < 0) {
            if (empty($validated['offset_coa_uid'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'offset_coa_uid' => ['Akun penyeimbang untuk kerugian penjualan aset wajib dipilih.']
                ]);
            }
            $coa = ChartOfAccount::find($validated['offset_coa_uid']);
            if ($coa->tipe !== 'expense') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'offset_coa_uid' => ['Akun penyeimbang untuk kerugian penjualan aset harus bertipe Beban/Biaya.']
                ]);
            }
        }

        $soldAsset = DB::transaction(function () use ($asset, $validated, $nilaiBukuSaatJual, $nominalJual, $selisih) {
            $lockedAsset = Asset::where('uid', $asset->uid)->lockForUpdate()->first();

            $lockedAsset->update([
                'status' => 'dijual',
                'tanggal_jual' => $validated['tanggal_jual'],
                'nominal_jual' => $nominalJual,
                'nilai_buku_saat_jual' => $nilaiBukuSaatJual,
                'selisih_jual' => $selisih,
                'jual_cash_account_uid' => $validated['cash_account_uid'],
                'jual_offset_coa_uid' => $validated['offset_coa_uid'] ?? null,
                'catatan_jual' => $validated['catatan'] ?? null,
            ]);

            // Record cash inflow in cash ledger
            if ($nominalJual > 0) {
                $lockedAsset->cashLedgers()->create([
                    'store_uid' => $lockedAsset->store_uid,
                    'cash_account_uid' => $validated['cash_account_uid'],
                    'amount' => $nominalJual,
                    'tipe' => 'credit',
                    'kategori' => 'asset_sale',
                ]);
            }

            // Post 3-stage GL entry
            $ledgerService = app(\App\Services\LedgerPostingService::class);
            $ledgerService->postAssetSale($lockedAsset);

            ActivityLog::log(
                'sell_asset',
                "Menjual aset '{$lockedAsset->nama}' ({$lockedAsset->nomor_aset}) senilai Rp " . number_format($nominalJual) . " (Nilai Buku: Rp " . number_format($nilaiBukuSaatJual) . ", Selisih: Rp " . number_format($selisih) . ").",
                $lockedAsset
            );

            return $lockedAsset;
        });

        return response()->json([
            'message' => 'Penjualan aset berhasil dicatat.',
            'data' => $soldAsset->load(['category', 'cashAccount', 'offsetCoa', 'jualCashAccount', 'jualOffsetCoa']),
        ]);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $asset = Asset::find($uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if ($asset->status === 'dihapus') {
            return response()->json(['message' => 'Aset yang sudah dihapus tidak dapat diubah.'], 422);
        }

        if ($asset->status === 'dijual') {
            return response()->json(['message' => 'Aset yang sudah dijual tidak dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255'],
            'kode_aset' => ['nullable', 'string', 'max:100'],
            'nilai_residu' => ['nullable', 'integer', 'min:0'],
            'catatan' => ['nullable', 'string'],
        ]);

        $asset->update($validated);

        ActivityLog::log('update_asset', "Memperbarui info aset '{$asset->nama}' ({$asset->nomor_aset}).", $asset);

        return response()->json([
            'message' => 'Data aset berhasil diperbarui.',
            'data' => $asset->load(['category', 'cashAccount', 'offsetCoa', 'jualCashAccount', 'jualOffsetCoa']),
        ]);
    }

    public function destroy(string $uid): JsonResponse
    {
        $asset = Asset::find($uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if ($asset->status === 'dijual') {
            return response()->json(['message' => 'Aset yang sudah dijual tidak dapat dihapus.'], 422);
        }

        if ($asset->penyusutan()->exists()) {
            return response()->json([
                'message' => 'Aset tidak dapat dihapus karena sudah memiliki riwayat penyusutan. Batalkan riwayat penyusutan terlebih dahulu.',
                ], 422);
        }

        DB::transaction(function () use ($asset) {
            $nomorAset = $asset->nomor_aset;
            $nama = $asset->nama;
            $asset->delete();

            ActivityLog::log('delete_asset', "Menghapus aset '{$nama}' ({$nomorAset}).");
        });

        return response()->json(['message' => "Data aset '{$asset->nama}' berhasil dihapus."]);
    }
}
