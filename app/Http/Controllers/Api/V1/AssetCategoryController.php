<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AssetCategory;
use App\Models\ChartOfAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AssetCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = AssetCategory::with([
            'coaAsset',
            'coaAkumulasiPenyusutan',
            'coaBebanPenyusutan',
        ])
            ->withCount('assets')
            ->orderBy('kode')
            ->get();

        foreach ($categories as $cat) {
            $cat->quota = $cat->getExistingQuota();
        }

        return response()->json([
            'message' => 'Daftar kategori aset berhasil diambil.',
            'data' => $categories,
        ]);
    }

    public function show(string $uid): JsonResponse
    {
        $category = AssetCategory::with([
            'coaAsset',
            'coaAkumulasiPenyusutan',
            'coaBebanPenyusutan',
        ])
            ->withCount('assets')
            ->find($uid);

        if (!$category) {
            return response()->json(['message' => 'Kategori aset tidak ditemukan.'], 404);
        }

        $category->quota = $category->getExistingQuota();

        return response()->json(['data' => $category]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode' => ['nullable', 'string', 'max:50', Rule::unique('asset_categories', 'kode')],
            'nama' => ['required', 'string', 'max:150'],
            'coa_asset_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'coa_akumulasi_penyusutan_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'coa_beban_penyusutan_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $this->validateCoaTypes($validated);

        $category = DB::transaction(function () use ($validated) {
            $nama = trim($validated['nama']);

            $parentAsetTetap = ChartOfAccount::where('kode', '1-2000')->first();
            $parentBebanPenyusutan = ChartOfAccount::where('kode', '5-4000')->first();

            // 1. Resolve / Auto-create COA Aset (1-2xxx)
            $coaAssetUid = $validated['coa_asset_uid'] ?? null;
            if (!$coaAssetUid) {
                $coaAsset = $this->findOrCreateCoaForAsset($nama, 'asset', 'debit', false, $parentAsetTetap?->uid);
                $coaAssetUid = $coaAsset->uid;
            }

            // 2. Resolve / Auto-create COA Akumulasi Penyusutan (1-2xx9)
            $coaAkumulasiUid = $validated['coa_akumulasi_penyusutan_uid'] ?? null;
            if (!$coaAkumulasiUid) {
                $coaAkumulasi = $this->findOrCreateCoaForAsset("Akumulasi Penyusutan {$nama}", 'asset', 'kredit', true, $parentAsetTetap?->uid);
                $coaAkumulasiUid = $coaAkumulasi->uid;
            }

            // 3. Resolve / Auto-create COA Beban Penyusutan (5-4xxx)
            $coaBebanUid = $validated['coa_beban_penyusutan_uid'] ?? null;
            if (!$coaBebanUid) {
                $coaBeban = $this->findOrCreateCoaForExpense("Beban Penyusutan {$nama}", $parentBebanPenyusutan?->uid);
                $coaBebanUid = $coaBeban->uid;
            }

            $kode = $validated['kode'] ?? null;
            if (empty($kode)) {
                $count = AssetCategory::count() + 1;
                $kode = 'KAT-AST-' . str_pad($count, 2, '0', STR_PAD_LEFT);
                while (AssetCategory::where('kode', $kode)->exists()) {
                    $count++;
                    $kode = 'KAT-AST-' . str_pad($count, 2, '0', STR_PAD_LEFT);
                }
            }

            $catData = [
                'kode' => $kode,
                'nama' => $nama,
                'coa_asset_uid' => $coaAssetUid,
                'coa_akumulasi_penyusutan_uid' => $coaAkumulasiUid,
                'coa_beban_penyusutan_uid' => $coaBebanUid,
                'keterangan' => $validated['keterangan'] ?? null,
            ];

            if (\App\Support\StoreContext::uid()) {
                $catData['store_uid'] = \App\Support\StoreContext::uid();
            }

            $category = AssetCategory::create($catData);

            ActivityLog::log('create_asset_category', "Membuat kategori aset '{$category->nama}' ({$category->kode}).", $category);

            return $category;
        });

        return response()->json([
            'message' => 'Kategori aset berhasil dibuat.',
            'data' => $category->load(['coaAsset', 'coaAkumulasiPenyusutan', 'coaBebanPenyusutan']),
        ], 201);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $category = AssetCategory::find($uid);
        if (!$category) {
            return response()->json(['message' => 'Kategori aset tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'kode' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('asset_categories', 'kode')->ignore($category->uid, 'uid')],
            'nama' => ['sometimes', 'required', 'string', 'max:150'],
            'coa_asset_uid' => ['sometimes', 'required', 'exists:chart_of_accounts,uid'],
            'coa_akumulasi_penyusutan_uid' => ['sometimes', 'required', 'exists:chart_of_accounts,uid'],
            'coa_beban_penyusutan_uid' => ['sometimes', 'required', 'exists:chart_of_accounts,uid'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $merged = array_merge($category->toArray(), $validated);
        $this->validateCoaTypes($merged);

        $category->update($validated);

        ActivityLog::log('update_asset_category', "Memperbarui kategori aset '{$category->nama}' ({$category->kode}).", $category);

        return response()->json([
            'message' => 'Kategori aset berhasil diperbarui.',
            'data' => $category->load(['coaAsset', 'coaAkumulasiPenyusutan', 'coaBebanPenyusutan']),
        ]);
    }

    public function destroy(string $uid): JsonResponse
    {
        $category = AssetCategory::find($uid);
        if (!$category) {
            return response()->json(['message' => 'Kategori aset tidak ditemukan.'], 404);
        }

        if ($category->assets()->exists()) {
            return response()->json([
                'message' => 'Kategori tidak dapat dihapus karena masih memiliki data aset terkait.',
            ], 422);
        }

        $kode = $category->kode;
        $nama = $category->nama;
        $category->delete();

        ActivityLog::log('delete_asset_category', "Menghapus kategori aset '{$nama}' ({$kode}).");

        return response()->json(['message' => "Kategori aset '{$nama}' berhasil dihapus."]);
    }

    private function validateCoaTypes(array $data): void
    {
        if (!empty($data['coa_asset_uid'])) {
            $coaAsset = ChartOfAccount::find($data['coa_asset_uid']);
            if ($coaAsset && $coaAsset->tipe !== 'asset') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'coa_asset_uid' => ['Akun CoA Aset harus bertipe asset/aktiva.']
                ]);
            }
        }

        if (!empty($data['coa_akumulasi_penyusutan_uid'])) {
            $coaAkum = ChartOfAccount::find($data['coa_akumulasi_penyusutan_uid']);
            if ($coaAkum && $coaAkum->tipe !== 'asset') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'coa_akumulasi_penyusutan_uid' => ['Akun Akumulasi Penyusutan harus bertipe asset (kontra-aset).']
                ]);
            }
        }

        if (!empty($data['coa_beban_penyusutan_uid'])) {
            $coaBeban = ChartOfAccount::find($data['coa_beban_penyusutan_uid']);
            if ($coaBeban && $coaBeban->tipe !== 'expense') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'coa_beban_penyusutan_uid' => ['Akun Beban Penyusutan harus bertipe expense/beban.']
                ]);
            }
        }
    }

    private function findOrCreateCoaForAsset(string $nama, string $tipe, string $saldoNormal, bool $isAkumulasi = false, ?string $parentUid = null): ChartOfAccount
    {
        $existing = ChartOfAccount::where('nama', $nama)->first();
        if ($existing) {
            return $existing;
        }

        for ($i = 0; $i < 40; $i++) {
            $slot = $isAkumulasi ? (2500 + ($i * 10) + 9) : (2500 + ($i * 10));
            $kode = '1-' . $slot;
            if (!ChartOfAccount::where('kode', $kode)->exists()) {
                return ChartOfAccount::create([
                    'kode' => $kode,
                    'nama' => $nama,
                    'tipe' => $tipe,
                    'saldo_normal' => $saldoNormal,
                    'parent_uid' => $parentUid,
                    'is_active' => true,
                ]);
            }
        }

        $kode = '1-' . rand(2900, 2999);
        return ChartOfAccount::create([
            'kode' => $kode,
            'nama' => $nama,
            'tipe' => $tipe,
            'saldo_normal' => $saldoNormal,
            'parent_uid' => $parentUid,
            'is_active' => true,
        ]);
    }

    private function findOrCreateCoaForExpense(string $nama, ?string $parentUid = null): ChartOfAccount
    {
        $existing = ChartOfAccount::where('nama', $nama)->first();
        if ($existing) {
            return $existing;
        }

        for ($i = 1; $i <= 99; $i++) {
            $kode = '5-44' . str_pad($i, 2, '0', STR_PAD_LEFT);
            if (!ChartOfAccount::where('kode', $kode)->exists()) {
                return ChartOfAccount::create([
                    'kode' => $kode,
                    'nama' => $nama,
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                    'parent_uid' => $parentUid,
                    'is_active' => true,
                ]);
            }
        }

        $kode = '5-44' . rand(10, 99);
        return ChartOfAccount::create([
            'kode' => $kode,
            'nama' => $nama,
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
            'parent_uid' => $parentUid,
            'is_active' => true,
        ]);
    }
}
