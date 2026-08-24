<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockOpnameStoreRequest;
use App\Http\Requests\StockOpnameUpdateRequest;
use App\Jobs\FinalizeStockOpnameJob;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StockOpname;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StockOpnameController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StockOpname::query()->with(['user'])->withCount('items');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where('nomor_opname', 'ilike', "%{$keyword}%");
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_opname', 'status'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $opnames = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($opnames);
    }

    public function store(StockOpnameStoreRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $opname = DB::transaction(function () use ($validated, $request) {
            $nomorOpname = $this->generateNomorOpname();

            $opname = StockOpname::create([
                'store_uid' => StoreContext::uid(),
                'nomor_opname' => $nomorOpname,
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'draft',
                'user_uid' => $request->user()->uid,
            ]);

            if (! empty($validated['items'])) {
                $productUids = array_column($validated['items'], 'product_uid');
                $products = Product::with('productStores')
                    ->whereIn('uid', $productUids)
                    ->get()
                    ->keyBy('uid');

                foreach ($validated['items'] as $itemData) {
                    $product = $products->get($itemData['product_uid']);

                    if ($product) {
                        $stokSistem = (float) $product->stockPriceRecord(StoreContext::uid())->stok;
                        $stokFisik = $itemData['stok_fisik'];
                        $selisih = $stokFisik - $stokSistem;

                        $opname->items()->create([
                            'product_uid' => $product->uid,
                            'brand_uid' => $itemData['brand_uid'] ?? null,
                            'category_uid' => $itemData['category_uid'] ?? null,
                            'stok_sistem' => $stokSistem,
                            'stok_fisik' => $stokFisik,
                            'selisih' => $selisih,
                            'alasan' => $itemData['alasan'] ?? null,
                        ]);
                    }
                }
            }

            return $opname->load(['items.product', 'user']);
        });

        ActivityLog::log(
            'create_opname_draft',
            "Draft stock opname '{$opname->nomor_opname}' was created.",
            $opname,
            ['new' => $opname->toArray()]
        );

        return $this->responseSuccess($opname, 'Draft stock opname berhasil disimpan.', 201);
    }

    public function show(string $opname_uid): JsonResponse
    {
        $opname = StockOpname::with(['user'])->withCount('items')->find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($opname, 'Detail stock opname.');
    }

    public function showItems(Request $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        $items = $opname->items()
            ->with(['product'])
            ->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($items);
    }

    public function update(StockOpnameUpdateRequest $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat diperbarui.'], 422);
        }

        $validated = $request->validated();

        $opname->update([
            'catatan' => $validated['catatan'] ?? $opname->catatan,
        ]);

        ActivityLog::log(
            'update_opname_draft',
            "Draft stock opname '{$opname->nomor_opname}' was updated.",
            $opname,
            ['new' => $opname->toArray()]
        );

        return $this->responseSuccess($opname->load(['items.product', 'user']), 'Draft stock opname berhasil diperbarui.');
    }

    public function updateItems(Request $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang item-nya dapat diperbarui.'], 422);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => [
                'required',
                'string',
                Rule::exists('products', 'uid')->where('is_jasa', 0),
            ],
            'items.*.stok_fisik' => ['required', 'integer', 'min:0'],
            'items.*.brand_uid' => ['nullable', 'string', Rule::exists('brands', 'uid')],
            'items.*.category_uid' => ['nullable', 'string', Rule::exists('categories', 'uid')],
            'items.*.alasan' => ['nullable', 'string', 'max:1000'],
        ]);

        $updatedOpname = DB::transaction(function () use ($validated, $opname) {
            $opname->items()->delete();

            $productUids = array_column($validated['items'], 'product_uid');
            $products = Product::with('productStores')
                ->whereIn('uid', $productUids)
                ->get()
                ->keyBy('uid');

            foreach ($validated['items'] as $itemData) {
                $product = $products->get($itemData['product_uid']);

                if ($product) {
                    $stokSistem = (float) $product->stockPriceRecord(StoreContext::uid())->stok;
                    $stokFisik = $itemData['stok_fisik'];
                    $selisih = $stokFisik - $stokSistem;

                    $opname->items()->create([
                        'product_uid' => $product->uid,
                        'brand_uid' => $itemData['brand_uid'] ?? null,
                        'category_uid' => $itemData['category_uid'] ?? null,
                        'stok_sistem' => $stokSistem,
                        'stok_fisik' => $stokFisik,
                        'selisih' => $selisih,
                        'alasan' => $itemData['alasan'] ?? null,
                    ]);
                }
            }

            return $opname->load(['items.product', 'user']);
        });

        ActivityLog::log(
            'update_opname_items',
            "Items for stock opname '{$opname->nomor_opname}' were updated.",
            $updatedOpname,
            ['new' => $updatedOpname->toArray()]
        );

        return $this->responseSuccess($updatedOpname, 'Item stock opname berhasil diperbarui.');
    }

    public function finalize(Request $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat difinalisasi.'], 422);
        }

        if ($opname->items()->count() === 0) {
            return response()->json(['message' => 'Tidak dapat memfinalisasi stock opname tanpa item.'], 422);
        }

        $itemsCount = $opname->items()->count();

        // Lock for update before dispatching job
        DB::transaction(function () use ($opname, $itemsCount) {
            $opname->update([
                'status' => 'processing',
                'total_items' => $itemsCount,
                'processed_items' => 0,
                'progress' => 0,
                'error_message' => null,
            ]);
        });

        // Dispatch background job
        FinalizeStockOpnameJob::dispatch(
            $opname->uid,
            $request->user()->uid,
            StoreContext::uid()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Proses finalisasi stock opname dimulai di latar belakang.',
            'data' => $opname->fresh(),
        ], 202);
    }

    public function progress(Request $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        return $this->responseSuccess([
            'uid' => $opname->uid,
            'status' => $opname->status,
            'progress' => $opname->progress,
            'total_items' => $opname->total_items,
            'processed_items' => $opname->processed_items,
            'error_message' => $opname->error_message,
        ], 'Progress finalisasi stock opname.');
    }

    public function destroy(string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat dihapus.'], 422);
        }

        $nomorOpname = $opname->nomor_opname;
        $oldData = $opname->toArray();

        DB::transaction(function () use ($opname) {
            $opname->items()->delete();
            $opname->delete();
        });

        ActivityLog::log(
            'delete_opname_draft',
            "Draft stock opname '{$nomorOpname}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Draft stock opname berhasil dihapus.');
    }

    private function generateNomorOpname(): string
    {
        do {
            $number = 'OPN-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (StockOpname::withoutGlobalScopes()->where('nomor_opname', $number)->exists());

        return $number;
    }
}
