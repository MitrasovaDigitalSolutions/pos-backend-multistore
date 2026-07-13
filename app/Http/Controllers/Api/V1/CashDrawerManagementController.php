<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashDrawer;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CashDrawerManagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CashDrawer::query();

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where('nama', 'ilike', "%{$keyword}%");
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';

        $allowedSortColumns = ['nama', 'is_active', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        if ($request->boolean('all')) {
            $drawers = $query->get();
            return $this->responseSuccess($drawers, 'Daftar laci kasir berhasil dimuat.');
        }

        $drawers = $query->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($drawers);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:100', 'unique:cash_drawers,nama'],
            'saldo' => ['nullable', 'integer', 'min:0'],
        ]);

        $drawer = CashDrawer::create([
            'nama' => $validated['nama'],
            'saldo' => (int) ($validated['saldo'] ?? 0),
            'store_uid' => $request->user()?->store_uid ?? 'default',
        ]);

        ActivityLog::log(
            'create_cash_drawer',
            "Cash drawer '{$drawer->nama}' was created.",
            $drawer,
            ['new' => $drawer->toArray()]
        );

        return $this->responseSuccess($drawer, 'Laci kasir berhasil ditambahkan.', 201);
    }

    public function show(CashDrawer $cash_drawer_uid): JsonResponse
    {
        $cash_drawer_uid->loadCount('sessions');
        return $this->responseSuccess($cash_drawer_uid, 'Detail laci kasir berhasil dimuat.');
    }

    public function update(Request $request, CashDrawer $cash_drawer_uid): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:100', Rule::unique('cash_drawers', 'nama')->ignore($cash_drawer_uid->uid, 'uid')],
            'saldo' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $oldData = $cash_drawer_uid->toArray();
        $cash_drawer_uid->update([
            'nama' => $validated['nama'],
            'saldo' => (int) ($validated['saldo'] ?? $cash_drawer_uid->saldo),
            'is_active' => $validated['is_active'] ?? $cash_drawer_uid->is_active,
        ]);

        ActivityLog::log(
            'update_cash_drawer',
            "Cash drawer '{$cash_drawer_uid->nama}' was updated.",
            $cash_drawer_uid,
            ['old' => $oldData, 'new' => $cash_drawer_uid->toArray()]
        );

        return $this->responseSuccess($cash_drawer_uid, 'Laci kasir berhasil diperbarui.');
    }

    public function destroy(CashDrawer $cash_drawer_uid): JsonResponse
    {
        if ($cash_drawer_uid->sessions()->exists()) {
            return response()->json([
                'message' => 'Tidak dapat menghapus laci kasir yang memiliki riwayat sesi.',
                'status' => 'error',
            ], 409);
        }

        $drawerName = $cash_drawer_uid->nama;
        $oldData = $cash_drawer_uid->toArray();
        $cash_drawer_uid->delete();

        ActivityLog::log(
            'delete_cash_drawer',
            "Cash drawer '{$drawerName}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Laci kasir berhasil dihapus.');
    }
}
