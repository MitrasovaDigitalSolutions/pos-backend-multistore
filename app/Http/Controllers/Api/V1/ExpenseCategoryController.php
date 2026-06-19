<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    public function __construct()
    {
        $this->middleware('permission:view_expenses')->only(['index', 'show']);
        $this->middleware('permission:manage_expenses')->only(['store', 'update', 'destroy']);
    }

    public function index(): JsonResponse
    {
        $categories = ExpenseCategory::orderBy('nama')->get();
        return response()->json(['data' => $categories]);
    }

    public function show(int $id): JsonResponse
    {
        $category = ExpenseCategory::find($id);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }
        return response()->json(['data' => $category]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', 'unique:expense_categories,nama'],
            'keterangan' => ['nullable', 'string'],
            'is_recurring' => ['nullable', 'boolean'],
            'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
        ]);

        $category = ExpenseCategory::create($validated);
        return response()->json(['data' => $category], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = ExpenseCategory::find($id);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255', "unique:expense_categories,nama,{$id}"],
            'keterangan' => ['nullable', 'string'],
            'is_recurring' => ['nullable', 'boolean'],
            'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
        ]);

        $category->update($validated);
        return response()->json(['data' => $category]);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = ExpenseCategory::find($id);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }

        if ($category->expenses()->exists()) {
            return response()->json(['message' => 'Kategori tidak dapat dihapus karena sudah memiliki data transaksi pengeluaran.'], 422);
        }

        $category->delete();
        return response()->json(['message' => 'Kategori pengeluaran berhasil dihapus.']);
    }
}
