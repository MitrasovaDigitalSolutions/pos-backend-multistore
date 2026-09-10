<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\BomComponentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BomComponentTypeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = BomComponentType::query();

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nama', 'ilike', "%{$keyword}%")
                    ->orWhere('kode', 'ilike', "%{$keyword}%");
            });
        }

        if ($request->filled('kategori_bisnis')) {
            $query->where('kategori_bisnis', $request->string('kategori_bisnis'));
        }

        if ($request->has('is_main_driver')) {
            $query->where('is_main_driver', $request->boolean('is_main_driver'));
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';

        $allowedSortColumns = ['nama', 'kode', 'kategori_bisnis', 'is_main_driver', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        if ($request->boolean('all')) {
            $types = $query->get();
            return $this->responseSuccess($types, 'Daftar tipe komponen BOM berhasil dimuat.');
        }

        $types = $query->paginate($request->integer('per_page', 20));
        return $this->responsePaginated($types);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode' => ['required', 'string', 'max:50', 'unique:bom_component_types,kode'],
            'nama' => ['required', 'string', 'max:100'],
            'kategori_bisnis' => ['nullable', 'string', 'max:50'],
            'is_main_driver' => ['nullable', 'boolean'],
            'deskripsi' => ['nullable', 'string'],
        ]);

        $type = BomComponentType::create([
            'kode' => $validated['kode'],
            'nama' => $validated['nama'],
            'kategori_bisnis' => $validated['kategori_bisnis'] ?? 'general',
            'is_main_driver' => $validated['is_main_driver'] ?? false,
            'deskripsi' => $validated['deskripsi'] ?? null,
        ]);

        ActivityLog::log(
            'create_bom_component_type',
            "Tipe komponen BOM '{$type->nama}' ({$type->kode}) berhasil dibuat.",
            $type,
            ['new' => $type->toArray()]
        );

        return $this->responseSuccess($type, 'Tipe komponen BOM berhasil ditambahkan.', 201);
    }

    public function show(BomComponentType $component_type_uid): JsonResponse
    {
        return $this->responseSuccess($component_type_uid->loadCount('productBoms'), 'Detail tipe komponen BOM berhasil dimuat.');
    }

    public function update(Request $request, BomComponentType $component_type_uid): JsonResponse
    {
        $validated = $request->validate([
            'kode' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('bom_component_types', 'kode')->ignore($component_type_uid->uid, 'uid')],
            'nama' => ['sometimes', 'required', 'string', 'max:100'],
            'kategori_bisnis' => ['sometimes', 'nullable', 'string', 'max:50'],
            'is_main_driver' => ['sometimes', 'boolean'],
            'deskripsi' => ['nullable', 'string'],
        ]);

        $component_type_uid->update($validated);

        ActivityLog::log(
            'update_bom_component_type',
            "Tipe komponen BOM '{$component_type_uid->nama}' ({$component_type_uid->kode}) diperbarui.",
            $component_type_uid,
            ['new' => $component_type_uid->toArray()]
        );

        return $this->responseSuccess($component_type_uid, 'Tipe komponen BOM berhasil diperbarui.');
    }

    public function destroy(BomComponentType $component_type_uid): JsonResponse
    {
        if ($component_type_uid->productBoms()->exists()) {
            return $this->responseError('Tipe komponen tidak dapat dihapus karena masih digunakan pada resep BOM produk.', 422);
        }

        $old = $component_type_uid->toArray();
        $component_type_uid->delete();

        ActivityLog::log(
            'delete_bom_component_type',
            "Tipe komponen BOM '{$component_type_uid->nama}' dihapus.",
            null,
            ['old' => $old]
        );

        return $this->responseSuccess(null, 'Tipe komponen BOM berhasil dihapus.');
    }
}
