<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CoaCounterpartMapping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoaCounterpartMappingController extends Controller
{
    public function index(): JsonResponse
    {
        $mappings = CoaCounterpartMapping::with(['coa', 'counterpart'])->latest()->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Daftar mapping akun coa dan lawannya.',
            'data' => $mappings->map(fn ($m) => [
                'uid' => $m->uid,
                'coa_uid' => $m->coa_uid,
                'coa_nama' => $m->coa?->nama,
                'counterpart_coa_uid' => $m->counterpart_coa_uid,
                'counterpart_coa_nama' => $m->counterpart?->nama,
                'keterangan' => $m->keterangan,
                'created_at' => $m->created_at,
                'updated_at' => $m->updated_at,
            ]),
        ]);
    }

    public function getByUid(string $uid): JsonResponse
    {
        $mapping = CoaCounterpartMapping::with(['coa', 'counterpart'])
            ->where('coa_uid', $uid)
            ->first();

        if (! $mapping) {
            return response()->json([
                'status' => 'success',
                'message' => 'Mapping COA tidak ditemukan.',
                'data' => null,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Mapping COA ditemukan.',
            'data' => [
                'uid' => $mapping->uid,
                'coa_uid' => $mapping->coa_uid,
                'coa' => $mapping->coa?->kode . ' ' . $mapping->coa?->nama,
                'counterpart_coa_uid' => $mapping->counterpart_coa_uid,
                'counterpart_coa' => $mapping->counterpart?->kode . ' ' . $mapping->counterpart?->nama,
                'keterangan' => $mapping->keterangan,
                'created_at' => $mapping->created_at,
                'updated_at' => $mapping->updated_at,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateMapping($request);

        if (CoaCounterpartMapping::where('coa_uid', $data['coa_uid'])
            ->where('counterpart_coa_uid', $data['counterpart_coa_uid'])->exists()) {
            return response()->json(['message' => 'Mapping akun ini sudah ada.'], 422);
        }

        $mapping = CoaCounterpartMapping::create($data);

        return response()->json([
            'status' => 'success',
            'message' => 'Mapping COA berhasil dibuat.',
            'data' => $mapping->load(['coa', 'counterpart']),
        ], 201);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $mapping = CoaCounterpartMapping::find($uid);
        if (!$mapping) {
            return response()->json(['message' => 'Mapping tidak ditemukan.'], 404);
        }

        $data = $this->validateMapping($request);

        $exists = CoaCounterpartMapping::where('coa_uid', $data['coa_uid'])
            ->where('counterpart_coa_uid', $data['counterpart_coa_uid'])
            ->where('uid', '!=', $mapping->uid)
            ->exists();
        if ($exists) {
            return response()->json(['message' => 'Mapping akun ini sudah ada.'], 422);
        }

        $mapping->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'Pemetaan COA berhasil diperbarui.',
            'data' => $mapping->load(['coa', 'counterpart']),
        ]);
    }

    public function destroy(string $uid): JsonResponse
    {
        $mapping = CoaCounterpartMapping::find($uid);
        if (!$mapping) {
            return response()->json(['message' => 'Mapping tidak ditemukan.'], 404);
        }

        $mapping->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Mapping COA berhasil dihapus.',
        ]);
    }

    private function validateMapping(Request $request): array
    {
        return $request->validate([
            'coa_uid' => 'required|string|exists:chart_of_accounts,uid',
            'counterpart_coa_uid' => 'required|string|exists:chart_of_accounts,uid|different:coa_uid',
            'keterangan' => 'nullable|string|max:1000',
        ]);
    }
}
