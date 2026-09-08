<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PublicCatalogController extends Controller
{
    public function items(Request $request): JsonResponse
    {
        $query = Product::query()
            ->where('status', 'active')
            ->where(function ($q) {
                $q->where('is_jasa', false)->orWhereNull('is_jasa');
            })
            ->whereNull('archived_at')
            ->whereHas('category', function ($cq) {
                $isSqlite = DB::connection()->getDriverName() === 'sqlite';
                $like = $isSqlite ? 'like' : 'ilike';
                $cq->where('nama', 'not ' . $like, '%jasa%')
                   ->where('nama', 'not ' . $like, '%pijat%');
            });

        if ($request->filled('category_uid')) {
            $query->where('category_uid', $request->string('category_uid'));
        }

        if ($request->filled('q') || $request->filled('search')) {
            $search = $request->string('q') ?: $request->string('search');
            $isSqlite = DB::connection()->getDriverName() === 'sqlite';
            $like = $isSqlite ? 'like' : 'ilike';
            $query->where('nama', $like, "%{$search}%");
        }

        if ($request->boolean('in_stock_only')) {
            $query->where('stok', '>', 0);
        }

        $query->orderBy('nama')
            ->orderByDesc('stok')
            ->orderByDesc('created_at');

        $perPage = min((int) $request->integer('per_page', 20), 50);
        $products = $query->with('category')->paginate($perPage);

        $transformed = $products->through(function ($item) {
            return [
                'uid' => $item->uid,
                'nama' => $item->nama,
                'stok' => $item->stok,
                'kategori' => $item->category ? [
                    'uid' => $item->category->uid,
                    'nama' => $item->category->nama,
                ] : null,
            ];
        });

        return response()->json($transformed);
    }

    public function categories(Request $request): JsonResponse
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $like = $isSqlite ? 'like' : 'ilike';

        $categories = Category::query()
            ->where('nama', 'not ' . $like, '%jasa%')
            ->where('nama', 'not ' . $like, '%pijat%')
            ->whereHas('products', function ($pq) {
                $pq->where('status', 'active')
                   ->where(function ($q) {
                       $q->where('is_jasa', false)->orWhereNull('is_jasa');
                   })
                   ->whereNull('archived_at');
            })
            ->orderBy('nama')
            ->get(['uid', 'nama']);

        return response()->json(['data' => $categories]);
    }
}
