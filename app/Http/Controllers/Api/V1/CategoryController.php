<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ActivityLog;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Category::query();

        if (\App\Support\StoreContext::enabled()) {
            $storeUid = \App\Support\StoreContext::uid();
            $query->selectRaw(
                "categories.*, (SELECT cpc.parent_category_uid
                   FROM category_parent_category cpc
                   JOIN parent_categories pc ON pc.uid = cpc.parent_category_uid
                  WHERE cpc.category_uid = categories.uid AND pc.store_uid = ?
                  LIMIT 1) as parent_category_uid",
                [$storeUid]
            );
        }

        // Support searching
        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where('nama', 'ilike', "%{$keyword}%");
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        
        $allowedSortColumns = ['nama', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        // Return paginated or all
        if ($request->boolean('all')) {
            $categories = $query->get();
            return $this->responseSuccess($categories, 'Daftar kategori berhasil dimuat.');
        }

        $categories = $query->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($categories);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', 'unique:categories,nama'],
        ]);

        $category = Category::create([
            'nama' => $validated['nama'],
        ]);

        ActivityLog::log(
            'create_category',
            "Category '{$category->nama}' was created.",
            $category,
            ['new' => $category->toArray()]
        );

        return $this->responseSuccess($category, 'Kategori berhasil ditambahkan.', 201);
    }

    public function show(Category $category_uid): JsonResponse
    {
        return $this->responseSuccess($category_uid, 'Detail kategori berhasil dimuat.');
    }

    public function update(Request $request, Category $category_uid): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', Rule::unique('categories', 'nama')->ignore($category_uid->uid, 'uid')],
        ]);

        $oldData = $category_uid->toArray();
        $category_uid->update(['nama' => $validated['nama']]);

        ActivityLog::log(
            'update_category',
            "Category '{$category_uid->nama}' was updated.",
            $category_uid,
            ['old' => $oldData, 'new' => $category_uid->toArray()]
        );

        return $this->responseSuccess($category_uid, 'Kategori berhasil diperbarui.');
    }

    public function destroy(Category $category_uid): JsonResponse
    {
        $categoryName = $category_uid->nama;
        $oldData = $category_uid->toArray();

        $category_uid->delete();

        ActivityLog::log(
            'delete_category',
            "Category '{$categoryName}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Kategori berhasil dihapus.');
    }
}

