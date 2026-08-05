<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ParentCategory;
use App\Models\ActivityLog;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class ParentCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ParentCategory::query()->withCount('categories')->with('categories');

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $query->where('nama', 'ilike', "%{$search}%");
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSortColumns = ['nama', 'created_at', 'categories_count'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        if ($request->boolean('all')) {
            return response()->json(['data' => $query->get(), 'message' => 'Daftar parent kategori berhasil dimuat.']);
        }

        return response()->json($query->paginate($request->integer('per_page', 15)));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', Rule::unique('parent_categories', 'nama')->where('store_uid', StoreContext::uid())],
        ]);

        $parentCategory = ParentCategory::create([
            'nama' => $validated['nama'],
        ]);

        ActivityLog::log('create_parent_category', "Parent category '{$parentCategory->nama}' was created.", $parentCategory, ['new' => $parentCategory->toArray()]);

        return response()->json(['data' => $parentCategory, 'message' => 'Parent kategori berhasil ditambahkan.'], 201);
    }

    public function show(string $parent_category_uid): JsonResponse
    {
        $parentCategory = ParentCategory::find($parent_category_uid);
        if (!$parentCategory) {
            return response()->json(['message' => 'Parent kategori tidak ditemukan.'], 404);
        }
        return response()->json(['data' => $parentCategory->loadCount('categories'), 'message' => 'Detail parent kategori berhasil dimuat.']);
    }

    public function update(Request $request, string $parent_category_uid): JsonResponse
    {
        $parentCategory = ParentCategory::find($parent_category_uid);
        if (!$parentCategory) {
            return response()->json(['message' => 'Parent kategori tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($parentCategory);

        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255', Rule::unique('parent_categories', 'nama')->where('store_uid', StoreContext::uid())->ignore($parentCategory->uid, 'uid')],
        ]);

        $oldData = $parentCategory->toArray();
        $parentCategory->update(['nama' => $validated['nama']]);

        ActivityLog::log('update_parent_category', "Parent category '{$parentCategory->nama}' was updated.", $parentCategory, [
            'old' => $oldData,
            'new' => $parentCategory->toArray(),
        ]);

        return response()->json(['data' => $parentCategory, 'message' => 'Parent kategori berhasil diperbarui.']);
    }

    public function destroy(string $parent_category_uid): JsonResponse
    {
        $parentCategory = ParentCategory::find($parent_category_uid);
        if (!$parentCategory) {
            return response()->json(['message' => 'Parent kategori tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($parentCategory);

        $nama = $parentCategory->nama;
        $oldData = $parentCategory->toArray();

        $parentCategory->delete();

        ActivityLog::log('delete_parent_category', "Parent category '{$nama}' was deleted.", null, ['old' => $oldData]);

        return response()->json(['message' => 'Parent kategori berhasil dihapus.']);
    }

    public function assign(Request $request, string $parent_category_uid): JsonResponse
    {
        $parentCategory = ParentCategory::find($parent_category_uid);
        if (!$parentCategory) {
            return response()->json(['message' => 'Parent kategori tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($parentCategory);

        $validated = $request->validate([
            'category_uid' => ['required', 'array'],
            'category_uid.*' => ['required', 'string', 'exists:categories,uid'],
        ]);

        $categoryUids = $validated['category_uid'];

        DB::transaction(function () use ($parentCategory, $categoryUids) {
            DB::table('category_parent_category')->where('parent_category_uid', $parentCategory->uid)->delete();
            if (!empty($categoryUids)) {
                $rows = array_map(fn ($cuid) => [
                    'category_uid' => $cuid,
                    'parent_category_uid' => $parentCategory->uid,
                ], $categoryUids);
                DB::table('category_parent_category')->insert($rows);
            }
        });

        ActivityLog::log('assign_parent_category', "Assigned " . count($categoryUids) . " categories to parent category '{$parentCategory->nama}'", $parentCategory, ['category_uids' => $categoryUids]);

        return response()->json(['data' => ['assigned' => count($categoryUids)], 'message' => 'Kategori berhasil di-assign ke parent kategori.']);
    }
}
