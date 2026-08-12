<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExpenseCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = ExpenseCategory::orderBy('nama')->get();
        return response()->json(['data' => $categories]);
    }

    public function show(string $expense_category_uid): JsonResponse
    {
        $category = ExpenseCategory::find($expense_category_uid);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }
        return response()->json(['data' => $category]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', Rule::unique('expense_categories', 'nama')->where('store_uid', StoreContext::uid())],
            'keterangan' => ['nullable', 'string'],
            'is_recurring' => ['nullable', 'boolean'],
            'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
            'chart_of_account_uid' => ['nullable', 'string', 'exists:chart_of_accounts,uid'],
        ]);

        $category = ExpenseCategory::create($validated);
        return response()->json(['data' => $category], 201);
    }

    public function update(Request $request, string $expense_category_uid): JsonResponse
    {
        $category = ExpenseCategory::find($expense_category_uid);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($category);

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('expense_categories', 'nama')->where('store_uid', StoreContext::uid())->ignore($expense_category_uid, 'uid')],
            'keterangan' => ['nullable', 'string'],
            'is_recurring' => ['nullable', 'boolean'],
            'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
            'chart_of_account_uid' => ['nullable', 'string', 'exists:chart_of_accounts,uid'],
        ]);

        $category->update($validated);
        return response()->json(['data' => $category]);
    }

    public function destroy(string $expense_category_uid): JsonResponse
    {
        $category = ExpenseCategory::find($expense_category_uid);
        if (!$category) {
            return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($category);

        if ($category->expenses()->exists()) {
            return response()->json(['message' => 'Kategori tidak dapat dihapus karena sudah memiliki data transaksi pengeluaran.'], 422);
        }

        $category->delete();
        return response()->json(['message' => 'Kategori pengeluaran berhasil dihapus.']);
    }
}
