<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnitController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Unit::query();

        // Support searching
        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nama', 'ilike', "%{$keyword}%")
                    ->orWhere('simbol', 'ilike', "%{$keyword}%");
            });
        }

        if ($request->filled('tipe')) {
            $query->where('tipe', $request->string('tipe'));
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';

        $allowedSortColumns = ['nama', 'simbol', 'tipe', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        if ($request->boolean('all')) {
            $units = $query->get();
            return $this->responseSuccess($units, 'Daftar satuan berhasil dimuat.');
        }

        $units = $query->paginate($request->integer('per_page', 20));
        return $this->responsePaginated($units);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:100', 'unique:units,nama'],
            'simbol' => ['required', 'string', 'max:30', 'unique:units,simbol'],
            'tipe' => ['nullable', 'string', 'in:kuantitas,berat,panjang,volume,luas,lainnya'],
            'deskripsi' => ['nullable', 'string'],
        ]);

        $unit = Unit::create([
            'nama' => $validated['nama'],
            'simbol' => $validated['simbol'],
            'tipe' => $validated['tipe'] ?? 'kuantitas',
            'deskripsi' => $validated['deskripsi'] ?? null,
        ]);

        ActivityLog::log(
            'create_unit',
            "Satuan '{$unit->nama} ({$unit->simbol})' berhasil dibuat.",
            $unit,
            ['new' => $unit->toArray()]
        );

        return $this->responseSuccess($unit, 'Satuan berhasil ditambahkan.', 201);
    }

    public function show(Unit $unit_uid): JsonResponse
    {
        return $this->responseSuccess($unit_uid->loadCount('products'), 'Detail satuan berhasil dimuat.');
    }

    public function update(Request $request, Unit $unit_uid): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('units', 'nama')->ignore($unit_uid->uid, 'uid')],
            'simbol' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('units', 'simbol')->ignore($unit_uid->uid, 'uid')],
            'tipe' => ['sometimes', 'required', 'string', 'in:kuantitas,berat,panjang,volume,luas,lainnya'],
            'deskripsi' => ['nullable', 'string'],
        ]);

        $unit_uid->update($validated);

        ActivityLog::log(
            'update_unit',
            "Satuan '{$unit_uid->nama} ({$unit_uid->simbol})' diperbarui.",
            $unit_uid,
            ['new' => $unit_uid->toArray()]
        );

        return $this->responseSuccess($unit_uid, 'Satuan berhasil diperbarui.');
    }

    public function destroy(Unit $unit_uid): JsonResponse
    {
        if ($unit_uid->products()->exists()) {
            return $this->responseError('Satuan tidak dapat dihapus karena masih digunakan oleh beberapa produk.', 422);
        }

        $old = $unit_uid->toArray();
        $unit_uid->delete();

        ActivityLog::log(
            'delete_unit',
            "Satuan '{$unit_uid->nama}' dihapus.",
            null,
            ['old' => $old]
        );

        return $this->responseSuccess(null, 'Satuan berhasil dihapus.');
    }
}
