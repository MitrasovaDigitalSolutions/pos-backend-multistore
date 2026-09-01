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
        $query = Asset::with(['category', 'cashAccount', 'offsetCoa', 'creator']);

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
        $totalHargaPerolehan = (int) Asset::where('status', '!=', 'dihapus')->sum('harga_perolehan');
        $totalPenyusutan = (int) Asset::where('status', '!=', 'dihapus')->sum('total_penyusutan');
        $totalNilaiBuku = (int) Asset::where('status', '!=', 'dihapus')->sum('nilai_buku');
        $totalAktif = Asset::where('status', 'aktif')->count();
        $totalHabisSusut = Asset::where('status', 'habis_susut')->count();

        return response()->json([
            'data' => [
                'total_harga_perolehan' => $totalHargaPerolehan,
                'total_penyusutan' => $totalPenyusutan,
                'total_nilai_buku' => $totalNilaiBuku,
                'total_aset_aktif' => $totalAktif,
                'total_aset_habis_susut' => $totalHabisSusut,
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
            'creator',
            'penyusutan.creator',
        ])->find($uid);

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
            'sumber_perolehan' => ['required', 'in:kas,non_kas'],
            'cash_account_uid' => ['required_if:sumber_perolehan,kas', 'nullable', 'exists:cash_accounts,uid'],
            'offset_coa_uid' => ['required_if:sumber_perolehan,non_kas', 'nullable', 'exists:chart_of_accounts,uid'],
            'catatan' => ['nullable', 'string'],
        ]);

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
            $validated['total_penyusutan'] = 0;
            $validated['nilai_buku'] = $validated['harga_perolehan'];
            $validated['status'] = 'aktif';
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

    public function update(Request $request, string $uid): JsonResponse
    {
        $asset = Asset::find($uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if ($asset->status === 'dihapus') {
            return response()->json(['message' => 'Aset yang sudah dihapus tidak dapat diubah.'], 422);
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
            'data' => $asset->load(['category', 'cashAccount', 'offsetCoa']),
        ]);
    }

    public function destroy(string $uid): JsonResponse
    {
        $asset = Asset::find($uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if ($asset->penyusutan()->exists()) {
            return response()->json([
                'message' => 'Aset tidak dapat dihapus karena sudah memiliki riwayat penyusutan. Batalkan riwayat penyusutan terlebih dahulu.',
            ], 422);
        }

        DB::transaction(function () use ($asset) {
            // Restore cash ledger if was paid by cash
            if ($asset->sumber_perolehan === 'kas' && $asset->cash_account_uid) {
                // Remove or reverse cash ledger
                $asset->cashLedger()->delete();
            }

            $nomorAset = $asset->nomor_aset;
            $nama = $asset->nama;
            $asset->delete();

            ActivityLog::log('delete_asset', "Menghapus aset '{$nama}' ({$nomorAset}).");
        });

        return response()->json(['message' => "Data aset '{$asset->nama}' berhasil dihapus."]);
    }
}
