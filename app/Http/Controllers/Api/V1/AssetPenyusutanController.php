<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Asset;
use App\Models\AssetPenyusutan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssetPenyusutanController extends Controller
{
    public function index(string $asset_uid): JsonResponse
    {
        $asset = Asset::find($asset_uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        $penyusutans = AssetPenyusutan::with('creator')
            ->where('asset_uid', $asset_uid)
            ->orderByDesc('tanggal')
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $penyusutans]);
    }

    public function store(Request $request, string $asset_uid): JsonResponse
    {
        $asset = Asset::with('category')->find($asset_uid);
        if (!$asset) {
            return response()->json(['message' => 'Data aset tidak ditemukan.'], 404);
        }

        if (in_array($asset->status, ['habis_susut', 'dihapus', 'dijual'], true)) {
            return response()->json([
                'message' => "Aset dengan status '{$asset->status}' tidak dapat disusutkan lagi.",
            ], 422);
        }

        $maxSusut = (int) $asset->nilai_buku - (int) $asset->nilai_residu;
        if ($maxSusut <= 0) {
            return response()->json([
                'message' => 'Nilai buku aset sudah mencapai nilai residu minimum. Aset sudah habis disusutkan.',
            ], 422);
        }

        $validated = $request->validate([
            'tanggal' => ['required', 'date'],
            'nominal' => ['required', 'integer', 'min:1', "max:{$maxSusut}"],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ], [
            'nominal.max' => "Nominal penyusutan tidak boleh melebihi sisa nilai susut yang dapat dialokasikan (Maks: Rp " . number_format($maxSusut) . ").",
        ]);

        $penyusutan = DB::transaction(function () use ($asset, $validated) {
            $lockedAsset = Asset::where('uid', $asset->uid)->lockForUpdate()->first();

            $nominal = (int) $validated['nominal'];
            $nilaiSebelum = (int) $lockedAsset->nilai_buku;
            $nilaiSesudah = $nilaiSebelum - $nominal;

            $pys = AssetPenyusutan::create([
                'store_uid' => $lockedAsset->store_uid ?: \App\Support\StoreContext::uid(),
                'asset_uid' => $lockedAsset->uid,
                'tanggal' => $validated['tanggal'],
                'nominal' => $nominal,
                'nilai_buku_sebelum' => $nilaiSebelum,
                'nilai_buku_sesudah' => $nilaiSesudah,
                'keterangan' => $validated['keterangan'] ?? "Penyusutan aset {$lockedAsset->nama}",
            ]);

            $totalSusutBaru = (int) $lockedAsset->total_penyusutan + $nominal;
            $status = ($nilaiSesudah <= (int) $lockedAsset->nilai_residu) ? 'habis_susut' : 'aktif';

            $lockedAsset->update([
                'total_penyusutan' => $totalSusutBaru,
                'nilai_buku' => $nilaiSesudah,
                'status' => $status,
            ]);

            ActivityLog::log(
                'create_asset_penyusutan',
                "Mencatat penyusutan aset '{$lockedAsset->nama}' ({$pys->nomor_transaksi}) senilai Rp " . number_format($nominal),
                $pys
            );

            return $pys;
        });

        return response()->json([
            'message' => 'Penyusutan aset berhasil dicatat.',
            'data' => $penyusutan->load('creator'),
            'asset' => $asset->fresh(['category', 'cashAccount', 'offsetCoa']),
        ], 201);
    }

    public function bulkStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tanggal' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.asset_uid' => ['required', 'exists:assets,uid'],
            'items.*.nominal' => ['required', 'integer', 'min:1'],
            'items.*.keterangan' => ['nullable', 'string', 'max:255'],
        ]);

        $results = DB::transaction(function () use ($validated) {
            $created = [];
            foreach ($validated['items'] as $item) {
                $lockedAsset = Asset::where('uid', $item['asset_uid'])->lockForUpdate()->first();
                if (!$lockedAsset || in_array($lockedAsset->status, ['habis_susut', 'dihapus', 'dijual'], true)) {
                    continue;
                }

                $maxSusut = (int) $lockedAsset->nilai_buku - (int) $lockedAsset->nilai_residu;
                $nominal = min((int) $item['nominal'], max(0, $maxSusut));
                if ($nominal <= 0) {
                    continue;
                }

                $nilaiSebelum = (int) $lockedAsset->nilai_buku;
                $nilaiSesudah = $nilaiSebelum - $nominal;

                $pys = AssetPenyusutan::create([
                    'store_uid' => $lockedAsset->store_uid,
                    'asset_uid' => $lockedAsset->uid,
                    'tanggal' => $validated['tanggal'],
                    'nominal' => $nominal,
                    'nilai_buku_sebelum' => $nilaiSebelum,
                    'nilai_buku_sesudah' => $nilaiSesudah,
                    'keterangan' => $item['keterangan'] ?? "Penyusutan bulk {$lockedAsset->nama}",
                ]);

                $totalSusutBaru = (int) $lockedAsset->total_penyusutan + $nominal;
                $status = ($nilaiSesudah <= (int) $lockedAsset->nilai_residu) ? 'habis_susut' : 'aktif';

                $lockedAsset->update([
                    'total_penyusutan' => $totalSusutBaru,
                    'nilai_buku' => $nilaiSesudah,
                    'status' => $status,
                ]);

                $created[] = $pys;
            }

            return $created;
        });

        return response()->json([
            'message' => 'Penyusutan masal berhasil dieksekusi.',
            'total_processed' => count($results),
            'data' => $results,
        ], 201);
    }

    public function destroy(string $penyusutan_uid): JsonResponse
    {
        $penyusutan = AssetPenyusutan::with('asset')->find($penyusutan_uid);
        if (!$penyusutan) {
            return response()->json(['message' => 'Transaksi penyusutan tidak ditemukan.'], 404);
        }

        $asset = $penyusutan->asset;

        DB::transaction(function () use ($penyusutan, $asset) {
            $lockedAsset = Asset::where('uid', $asset->uid)->lockForUpdate()->first();

            $nominal = (int) $penyusutan->nominal;
            $minSusut = (int) ($lockedAsset->akumulasi_penyusutan_awal ?? 0);
            $totalSusutBaru = max($minSusut, (int) $lockedAsset->total_penyusutan - $nominal);
            $nilaiBukuBaru = (int) $lockedAsset->harga_perolehan - $totalSusutBaru;
            $status = ($nilaiBukuBaru <= (int) $lockedAsset->nilai_residu) ? 'habis_susut' : 'aktif';

            $lockedAsset->update([
                'total_penyusutan' => $totalSusutBaru,
                'nilai_buku' => $nilaiBukuBaru,
                'status' => $status,
            ]);

            $nomorPys = $penyusutan->nomor_transaksi;
            $penyusutan->delete();

            ActivityLog::log(
                'delete_asset_penyusutan',
                "Membatalkan log penyusutan '{$nomorPys}' pada aset '{$lockedAsset->nama}' senilai Rp " . number_format($nominal)
            );
        });

        return response()->json([
            'message' => 'Log penyusutan berhasil dibatalkan dan nilai buku aset dikembalikan.',
            'asset' => $asset->fresh(['category', 'cashAccount', 'offsetCoa']),
        ]);
    }
}
