<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductStore;
use App\Support\StoreContext;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class ProductStoreController extends Controller
{
    public function index(Request $request, string $product_uid): JsonResponse
    {
        $product = Product::findOrFail($product_uid);
        
        return response()->json(
            ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->get()
        );
    }

    public function assign(Request $request, string $product_uid): JsonResponse
    {
        if (!StoreContext::enabled()) {
            abort(409, 'Multistore is not enabled.');
        }

        $product = Product::findOrFail($product_uid);

        $validated = $request->validate([
            'store_uid'  => 'required|string',
            'stok'       => 'nullable|integer|min:0',
            'harga_beli' => 'nullable|integer|min:0',
            'harga_jual' => 'nullable|integer|min:0',
            'harga_grosir' => ['nullable', 'integer', 'min:0'],
            'min_qty_grosir' => ['nullable', 'integer', 'min:0'],
            'is_grosir' => ['nullable', 'boolean'],
            'margin'     => 'nullable|numeric',
            'status'     => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $user = $request->user();
        $target = $validated['store_uid'];

        if (!$user->can('manage_stores') && !$user->stores()->where('store_uid', $target)->exists()) {
            abort(403, 'Store not accessible.');
        }

        $attrs = [
            'stok'           => $request->input('stok', 0),
            'harga_beli'     => $request->input('harga_beli', $product->harga_beli ?? 0),
            'harga_jual'     => $request->input('harga_jual', $product->harga_jual ?? 0),
            'harga_beli_avg' => $request->input('harga_beli_avg', $product->harga_beli_avg),
            'harga_grosir' => $request->input('harga_grosir', $product->harga_grosir),
            'min_qty_grosir' => $request->input('min_qty_grosir', $product->min_qty_grosir),
            'is_grosir' => $request->input('is_grosir', $product->is_grosir),
            'margin'         => $request->input('margin', $product->margin ?? 0),
            'status'         => $request->input('status', 'active'),
        ];

        $record = ProductStore::withoutGlobalScope('store')->updateOrCreate(
            ['product_uid' => $product->uid, 'store_uid' => $target],
            $attrs
        );

        return response()->json($record, 201);
    }

    // ponytail: bulk assign 1 product ke banyak store sekaligus.
    public function assignBulk(Request $request, string $product_uid): JsonResponse
    {
        if (!StoreContext::enabled()) {
            abort(409, 'Multistore is not enabled.');
        }

        $product = Product::findOrFail($product_uid);

        $validated = $request->validate([
            'assignments'            => ['required', 'array', 'min:1'],
            'assignments.*.store_uid'  => ['required', 'string'],
            'assignments.*.stok'       => ['nullable', 'integer', 'min:0'],
            'assignments.*.harga_beli' => ['nullable', 'integer', 'min:0'],
            'assignments.*.harga_jual' => ['nullable', 'integer', 'min:0'],
            'assignments.*.harga_grosir' => ['nullable', 'integer', 'min:0'],
            'assignments.*.min_qty_grosir' => ['nullable', 'integer', 'min:0'],
            'assignments.*.is_grosir' => ['nullable', 'boolean'],
            'assignments.*.margin'     => ['nullable', 'numeric'],
            'assignments.*.status'     => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $user = $request->user();
        $canManageStores = $user->can('manage_stores');
        $userStores = $canManageStores ? null : $user->stores()->pluck('store_uid')->all();

        $results = [];
        foreach ($validated['assignments'] as $item) {
            $target = $item['store_uid'];
            if (!$canManageStores && !in_array($target, $userStores, true)) {
                abort(403, "Store {$target} not accessible.");
            }

            $attrs = [
                'stok'           => $item['stok'] ?? 0,
                'harga_beli'     => $item['harga_beli'] ?? ($product->harga_beli ?? 0),
                'harga_jual'     => $item['harga_jual'] ?? ($product->harga_jual ?? 0),
                'harga_beli_avg' => $item['harga_beli_avg'] ?? $product->harga_beli_avg,
                'harga_grosir' => $item['harga_grosir'] ?? $product->harga_grosir,
                'min_qty_grosir' => $item['min_qty_grosir'] ?? $product->min_qty_grosir,
                'is_grosir' => $item['is_grosir'] ?? $product->is_grosir,
                'margin'         => $item['margin'] ?? ($product->margin ?? 0),
                'status'         => $item['status'] ?? 'active',
            ];

            $results[] = ProductStore::withoutGlobalScope('store')->updateOrCreate(
                ['product_uid' => $product->uid, 'store_uid' => $target],
                $attrs
            );
        }

        return response()->json($results, 201);
    }

    public function update(Request $request, string $product_uid, string $store_uid): JsonResponse
    {
        if (!StoreContext::enabled()) {
            abort(409, 'Multistore is not enabled.');
        }

        $user = $request->user();
        if (!$user->can('manage_stores') && !$user->stores()->where('store_uid', $store_uid)->exists()) {
            abort(403, 'Store not accessible.');
        }

        $product = Product::findOrFail($product_uid);
        $record = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product->uid)
            ->where('store_uid', $store_uid)
            ->firstOrFail();

        $request->validate([
            'stok'       => 'nullable|integer|min:0',
            'harga_beli' => 'nullable|integer|min:0',
            'harga_jual' => 'nullable|integer|min:0',
            'harga_grosir' => 'nullable|integer|min:0',
            'min_qty_grosir' => 'nullable|integer|min:0',
            'is_grosir' => 'nullable|boolean',
            'margin'     => 'nullable|numeric',
            'status'     => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $record->update($request->only([
            'stok', 'harga_beli', 'harga_jual', 'harga_grosir', 'min_qty_grosir', 'is_grosir', 'harga_beli_avg', 'margin', 'status'
        ]));

        return response()->json($record);
    }

    public function detach(Request $request, string $product_uid, string $store_uid): JsonResponse
    {
        if (!StoreContext::enabled()) {
            abort(409, 'Multistore is not enabled.');
        }

        $user = $request->user();
        if (!$user->can('manage_stores') && !$user->stores()->where('store_uid', $store_uid)->exists()) {
            abort(403, 'Store not accessible.');
        }

        $product = Product::findOrFail($product_uid);
        $record = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product->uid)
            ->where('store_uid', $store_uid)
            ->firstOrFail();

        $record->delete();

        return response()->json(['message' => 'detached']);
    }
}
