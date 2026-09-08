<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AssetCategory;
use App\Models\ChartOfAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            'kode' => ['required', 'string', 'max:50', Rule::unique('asset_categories', 'kode')],
            'nama' => ['required', 'string', 'max:150'],
            'coa_asset_uid' => ['required', 'exists:chart_of_accounts,uid'],
            'coa_akumulasi_penyusutan_uid' => ['required', 'exists:chart_of_accounts,uid'],
            'coa_beban_penyusutan_uid' => ['required', 'exists:chart_of_accounts,uid'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $this->validateCoaTypes($validated);

        if (empty($validated['store_uid']) && \App\Support\StoreContext::uid()) {
            $validated['store_uid'] = \App\Support\StoreContext::uid();
        }

        $category = AssetCategory::create($validated);

        ActivityLog::log('create_asset_category', "Membuat kategori aset '{$category->nama}' ({$category->kode}).", $category);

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
}
