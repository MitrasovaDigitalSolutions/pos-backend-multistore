<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockOpnameStoreRequest;
use App\Http\Requests\StockOpnameUpdateRequest;
use App\Jobs\FinalizeStockOpnameJob;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\StockOpname;
use App\Services\StockOpnameSheetService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;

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
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_STOCK_OPNAME, true),
            403,
            'Pelaksanaan stock opname mandiri di toko cabang tidak diizinkan.'
        );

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
        ini_set('memory_limit', '512M');

        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        $perPage = min($request->integer('per_page', 25), 500);

        // 1. Calculate summary counters first via fast index scan on stock_opname_uid
        $summary = DB::table('stock_opname_items')
            ->where('stock_opname_uid', $opname_uid)
            ->selectRaw("
                COUNT(*) as total_count,
                COUNT(CASE WHEN selisih = 0 THEN 1 END) as match_count,
                COUNT(CASE WHEN selisih > 0 THEN 1 END) as positive_count,
                COUNT(CASE WHEN selisih < 0 THEN 1 END) as negative_count
            ")
            ->first();

        $totalCount = (int) ($summary->total_count ?? 0);

        // 2. Base query: Join only stock_opname_items + products (no 19k join overhead on categories/brands)
        $query = DB::table('stock_opname_items')
            ->where('stock_opname_items.stock_opname_uid', $opname_uid)
            ->join('products', 'products.uid', '=', 'stock_opname_items.product_uid')
            ->select([
                'stock_opname_items.uid',
                'stock_opname_items.product_uid',
                DB::raw("COALESCE(products.nama, 'Produk Tidak Dikenal') as nama"),
                'products.barcode',
                'stock_opname_items.stok_sistem',
                'stock_opname_items.stok_fisik',
                'stock_opname_items.selisih',
                'stock_opname_items.alasan',
                'stock_opname_items.category_uid as item_category_uid',
                'products.category_uid as product_category_uid',
                'stock_opname_items.brand_uid as item_brand_uid',
                'products.brand_uid as product_brand_uid',
                'stock_opname_items.updated_at',
                'stock_opname_items.created_at',
            ]);

        $hasFilters = false;

        // Search by name or barcode (utilizes indexes on products.nama and barcode)
        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $hasFilters = true;
            $keyword = (string) $search;
            $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($q) use ($keyword, $likeOp) {
                $q->where('products.nama', $likeOp, "%{$keyword}%")
                  ->orWhere('products.barcode', $likeOp, "%{$keyword}%");
            });
        }

        // Filter discrepancy / selisih type (utilizes index so_items_opname_selisih_idx)
        $filterSelisih = $request->input('filter_selisih') ?? $request->input('selisih_type');
        if ($filterSelisih === 'diff' || $filterSelisih === 'discrepancy') {
            $hasFilters = true;
            $query->where('stock_opname_items.selisih', '!=', 0);
        } elseif ($filterSelisih === 'match' || $filterSelisih === 'sesuai') {
            $hasFilters = true;
            $query->where('stock_opname_items.selisih', '=', 0);
        } elseif ($filterSelisih === 'plus' || $filterSelisih === 'positive') {
            $hasFilters = true;
            $query->where('stock_opname_items.selisih', '>', 0);
        } elseif ($filterSelisih === 'minus' || $filterSelisih === 'negative') {
            $hasFilters = true;
            $query->where('stock_opname_items.selisih', '<', 0);
        }

        // Category filter
        if ($request->filled('category_uid')) {
            $hasFilters = true;
            $catUid = $request->string('category_uid');
            $query->where(function ($q) use ($catUid) {
                $q->where('stock_opname_items.category_uid', $catUid)
                  ->orWhere(function ($sq) use ($catUid) {
                      $sq->whereNull('stock_opname_items.category_uid')
                         ->where('products.category_uid', $catUid);
                  });
            });
        }

        // Brand filter
        if ($request->filled('brand_uid')) {
            $hasFilters = true;
            $brandUid = $request->string('brand_uid');
            $query->where(function ($q) use ($brandUid) {
                $q->where('stock_opname_items.brand_uid', $brandUid)
                  ->orWhere(function ($sq) use ($brandUid) {
                      $sq->whereNull('stock_opname_items.brand_uid')
                         ->where('products.brand_uid', $brandUid);
                  });
            });
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = [
            'nama' => 'products.nama',
            'barcode' => 'products.barcode',
            'stok_sistem' => 'stock_opname_items.stok_sistem',
            'stok_fisik' => 'stock_opname_items.stok_fisik',
            'selisih' => 'stock_opname_items.selisih',
            'created_at' => 'stock_opname_items.created_at',
            'updated_at' => 'stock_opname_items.updated_at',
        ];

        $orderColumn = $allowedSort[$sortBy] ?? 'products.nama';
        $query->orderBy($orderColumn, $sortOrder);

        // Pagination execution (bypasses redundant count query if no filter is active)
        $currentPage = max(1, $request->integer('page', 1));

        if (! $hasFilters) {
            $totalFiltered = $totalCount;
            $items = $query->forPage($currentPage, $perPage)->get();
        } else {
            $totalFiltered = (clone $query)->count();
            $items = $query->forPage($currentPage, $perPage)->get();
        }

        // 3. Ultra-fast batch resolution of Category & Brand names ONLY for the current page items (<25 IDs)
        $categoryUids = [];
        $brandUids = [];
        foreach ($items as $item) {
            $cUid = $item->item_category_uid ?: $item->product_category_uid;
            if ($cUid) $categoryUids[$cUid] = true;

            $bUid = $item->item_brand_uid ?: $item->product_brand_uid;
            if ($bUid) $brandUids[$bUid] = true;
        }

        $categoryMap = ! empty($categoryUids)
            ? DB::table('categories')->whereIn('uid', array_keys($categoryUids))->pluck('nama', 'uid')->toArray()
            : [];

        $brandMap = ! empty($brandUids)
            ? DB::table('brands')->whereIn('uid', array_keys($brandUids))->pluck('nama', 'uid')->toArray()
            : [];

        $data = $items->map(function ($item) use ($categoryMap, $brandMap) {
            $catUid = $item->item_category_uid ?: $item->product_category_uid;
            $bUid = $item->item_brand_uid ?: $item->product_brand_uid;

            return [
                'uid' => (string) $item->uid,
                'product_uid' => (string) $item->product_uid,
                'nama' => (string) $item->nama,
                'barcode' => $item->barcode !== null ? (string) $item->barcode : null,
                'stok_sistem' => (float) $item->stok_sistem,
                'stok_fisik' => (float) $item->stok_fisik,
                'selisih' => (float) $item->selisih,
                'alasan' => $item->alasan !== null ? (string) $item->alasan : null,
                'category_uid' => $catUid !== null ? (string) $catUid : null,
                'category_name' => $catUid && isset($categoryMap[$catUid]) ? (string) $categoryMap[$catUid] : null,
                'brand_uid' => $bUid !== null ? (string) $bUid : null,
                'brand_name' => $bUid && isset($brandMap[$bUid]) ? (string) $brandMap[$bUid] : null,
            ];
        });

        $lastPage = max(1, (int) ceil($totalFiltered / $perPage));

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $totalFiltered,
            ],
            'summary' => [
                'total_count' => (int) ($summary->total_count ?? 0),
                'match_count' => (int) ($summary->match_count ?? 0),
                'positive_count' => (int) ($summary->positive_count ?? 0),
                'negative_count' => (int) ($summary->negative_count ?? 0),
            ],
        ]);
    }

    public function scanItem(Request $request, string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat diperbarui.'], 422);
        }

        $validated = $request->validate([
            'barcode' => ['required', 'string'],
            'stok_fisik' => ['nullable', 'numeric', 'min:0'],
        ]);

        $barcode = trim($validated['barcode']);
        $product = Product::where('barcode', $barcode)
            ->whereNull('archived_at')
            ->where('is_jasa', 0)
            ->first();

        if (! $product) {
            return response()->json(['message' => "Produk dengan barcode '{$barcode}' tidak ditemukan."], 404);
        }

        if ($request->has('is_raw_material') && (bool) $product->is_raw_material !== $request->boolean('is_raw_material')) {
            return response()->json(['message' => "Produk dengan tipe tersebut tidak sesuai."], 422);
        }

        $existingItem = DB::table('stock_opname_items')
            ->where('stock_opname_uid', $opname_uid)
            ->where('product_uid', $product->uid)
            ->first();

        $storeUid = StoreContext::uid();
        $now = now();

        if ($existingItem) {
            $newStokFisik = isset($validated['stok_fisik'])
                ? (float) $validated['stok_fisik']
                : ((float) $existingItem->stok_fisik + 1);

            $stokSistem = (float) $existingItem->stok_sistem;
            $selisih = $newStokFisik - $stokSistem;

            DB::table('stock_opname_items')
                ->where('uid', $existingItem->uid)
                ->update([
                    'stok_fisik' => $newStokFisik,
                    'selisih' => $selisih,
                    'updated_at' => $now,
                ]);

            $itemUid = $existingItem->uid;
        } else {
            $stokSistem = (float) $product->stockPriceRecord($storeUid)->stok;
            $newStokFisik = isset($validated['stok_fisik']) ? (float) $validated['stok_fisik'] : 1.0;
            $selisih = $newStokFisik - $stokSistem;
            $itemUid = (string) Str::uuid();

            DB::table('stock_opname_items')->insert([
                'uid' => $itemUid,
                'store_uid' => $storeUid,
                'stock_opname_uid' => $opname->uid,
                'product_uid' => $product->uid,
                'brand_uid' => $product->brand_uid,
                'category_uid' => $product->category_uid,
                'stok_sistem' => $stokSistem,
                'stok_fisik' => $newStokFisik,
                'selisih' => $selisih,
                'alasan' => 'Opname rutin',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $item = DB::table('stock_opname_items')
            ->where('stock_opname_items.uid', $itemUid)
            ->leftJoin('products', 'products.uid', '=', 'stock_opname_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid)'))
            ->leftJoin('brands', 'brands.uid', '=', DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid)'))
            ->select([
                'stock_opname_items.uid',
                'stock_opname_items.product_uid',
                DB::raw("COALESCE(products.nama, 'Produk Tidak Dikenal') as nama"),
                'products.barcode',
                'stock_opname_items.stok_sistem',
                'stock_opname_items.stok_fisik',
                'stock_opname_items.selisih',
                'stock_opname_items.alasan',
                DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid) as category_uid'),
                'categories.nama as category_name',
                DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid) as brand_uid'),
                'brands.nama as brand_name',
            ])
            ->first();

        $formatted = [
            'uid' => (string) $item->uid,
            'product_uid' => (string) $item->product_uid,
            'nama' => (string) $item->nama,
            'barcode' => $item->barcode !== null ? (string) $item->barcode : null,
            'stok_sistem' => (float) $item->stok_sistem,
            'stok_fisik' => (float) $item->stok_fisik,
            'selisih' => (float) $item->selisih,
            'alasan' => $item->alasan !== null ? (string) $item->alasan : null,
            'category_uid' => $item->category_uid !== null ? (string) $item->category_uid : null,
            'category_name' => $item->category_name !== null ? (string) $item->category_name : null,
            'brand_uid' => $item->brand_uid !== null ? (string) $item->brand_uid : null,
            'brand_name' => $item->brand_name !== null ? (string) $item->brand_name : null,
        ];

        return $this->responseSuccess($formatted, 'Produk berhasil dicatat dalam opname.');
    }

    public function updateSingleItem(Request $request, string $opname_uid, string $item_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat diperbarui.'], 422);
        }

        $validated = $request->validate([
            'stok_fisik' => ['nullable', 'numeric', 'min:0'],
            'alasan' => ['nullable', 'string', 'max:1000'],
            'brand_uid' => ['nullable', 'string', Rule::exists('brands', 'uid')],
            'category_uid' => ['nullable', 'string', Rule::exists('categories', 'uid')],
        ]);

        $itemRecord = DB::table('stock_opname_items')
            ->where('uid', $item_uid)
            ->where('stock_opname_uid', $opname_uid)
            ->first();

        if (! $itemRecord) {
            return response()->json(['message' => 'Item stock opname tidak ditemukan.'], 404);
        }

        $updates = ['updated_at' => now()];

        if (array_key_exists('stok_fisik', $validated)) {
            $stokFisik = (float) $validated['stok_fisik'];
            $updates['stok_fisik'] = $stokFisik;
            $updates['selisih'] = $stokFisik - (float) $itemRecord->stok_sistem;
        }

        if (array_key_exists('alasan', $validated)) {
            $updates['alasan'] = $validated['alasan'];
        }

        if (array_key_exists('brand_uid', $validated)) {
            $updates['brand_uid'] = $validated['brand_uid'];
        }

        if (array_key_exists('category_uid', $validated)) {
            $updates['category_uid'] = $validated['category_uid'];
        }

        DB::table('stock_opname_items')->where('uid', $item_uid)->update($updates);

        $item = DB::table('stock_opname_items')
            ->where('stock_opname_items.uid', $item_uid)
            ->leftJoin('products', 'products.uid', '=', 'stock_opname_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid)'))
            ->leftJoin('brands', 'brands.uid', '=', DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid)'))
            ->select([
                'stock_opname_items.uid',
                'stock_opname_items.product_uid',
                DB::raw("COALESCE(products.nama, 'Produk Tidak Dikenal') as nama"),
                'products.barcode',
                'stock_opname_items.stok_sistem',
                'stock_opname_items.stok_fisik',
                'stock_opname_items.selisih',
                'stock_opname_items.alasan',
                DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid) as category_uid'),
                'categories.nama as category_name',
                DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid) as brand_uid'),
                'brands.nama as brand_name',
            ])
            ->first();

        $formatted = [
            'uid' => (string) $item->uid,
            'product_uid' => (string) $item->product_uid,
            'nama' => (string) $item->nama,
            'barcode' => $item->barcode !== null ? (string) $item->barcode : null,
            'stok_sistem' => (float) $item->stok_sistem,
            'stok_fisik' => (float) $item->stok_fisik,
            'selisih' => (float) $item->selisih,
            'alasan' => $item->alasan !== null ? (string) $item->alasan : null,
            'category_uid' => $item->category_uid !== null ? (string) $item->category_uid : null,
            'category_name' => $item->category_name !== null ? (string) $item->category_name : null,
            'brand_uid' => $item->brand_uid !== null ? (string) $item->brand_uid : null,
            'brand_name' => $item->brand_name !== null ? (string) $item->brand_name : null,
        ];

        return $this->responseSuccess($formatted, 'Item opname berhasil diperbarui.');
    }

    public function destroySingleItem(string $opname_uid, string $item_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat diperbarui.'], 422);
        }

        DB::table('stock_opname_items')
            ->where('uid', $item_uid)
            ->where('stock_opname_uid', $opname_uid)
            ->delete();

        return $this->responseSuccess(null, 'Item berhasil dihapus dari opname.');
    }

    public function clearItems(string $opname_uid): JsonResponse
    {
        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang dapat diperbarui.'], 422);
        }

        DB::table('stock_opname_items')
            ->where('stock_opname_uid', $opname_uid)
            ->delete();

        return $this->responseSuccess(null, 'Seluruh item opname berhasil dikosongkan.');
    }

    public function showAllItems(string $opname_uid): JsonResponse
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', '300');

        $opname = StockOpname::find($opname_uid);

        if (! $opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        $rawItems = DB::table('stock_opname_items')
            ->where('stock_opname_items.stock_opname_uid', $opname_uid)
            ->leftJoin('products', 'products.uid', '=', 'stock_opname_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid)'))
            ->leftJoin('brands', 'brands.uid', '=', DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid)'))
            ->select([
                'stock_opname_items.uid',
                'stock_opname_items.product_uid',
                DB::raw("COALESCE(products.nama, 'Produk Tidak Dikenal') as nama"),
                'products.barcode',
                'stock_opname_items.stok_sistem',
                'stock_opname_items.stok_fisik',
                'stock_opname_items.selisih',
                'stock_opname_items.alasan',
                DB::raw('COALESCE(stock_opname_items.category_uid, products.category_uid) as category_uid'),
                'categories.nama as category_name',
                DB::raw('COALESCE(stock_opname_items.brand_uid, products.brand_uid) as brand_uid'),
                'brands.nama as brand_name',
            ])
            ->orderBy('stock_opname_items.created_at', 'asc')
            ->get();

        $data = $rawItems->map(function ($item) {
            return [
                'uid' => (string) $item->uid,
                'product_uid' => (string) $item->product_uid,
                'nama' => (string) $item->nama,
                'barcode' => $item->barcode !== null ? (string) $item->barcode : null,
                'stok_sistem' => (float) $item->stok_sistem,
                'stok_fisik' => (float) $item->stok_fisik,
                'selisih' => (float) $item->selisih,
                'alasan' => $item->alasan !== null ? (string) $item->alasan : null,
                'category_uid' => $item->category_uid !== null ? (string) $item->category_uid : null,
                'category_name' => $item->category_name !== null ? (string) $item->category_name : null,
                'brand_uid' => $item->brand_uid !== null ? (string) $item->brand_uid : null,
                'brand_name' => $item->brand_name !== null ? (string) $item->brand_name : null,
            ];
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Seluruh data item opname berhasil dimuat',
            'data' => $data,
        ]);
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

        if (StoreContext::enabled() && ! StoreContext::current()?->is_central) {
            $requiresApproval = AppSetting::withoutGlobalScope('store')
                ->where('key', AppSetting::BRANCH_OPNAME_REQUIRES_APPROVAL)
                ->value('value') ?? 'true';
            if ($requiresApproval === 'true') {
                abort(403, 'Finalisasi stock opname cabang memerlukan persetujuan dari Gudang Pusat.');
            }
        }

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

    public function downloadSheetPdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        return StockOpnameSheetService::pdfResponse($request->query('category'), StoreContext::uid());
    }

    public function downloadSheetXlsx(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        return StockOpnameSheetService::xlsxResponse($request->query('category'), StoreContext::uid());
    }

    public function import(Request $request): JsonResponse
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', '300');

        $parse = $this->parseImportFile($request);
        if ($parse['error']) {
            return $parse['error'];
        }

        $items = $this->matchImportProducts($parse['parsed'], $parse['skipped']);

        if (empty($items)) {
            return response()->json([
                'message' => 'Tidak ada barcode yang cocok dengan produk di database.',
                'skipped' => $parse['skipped'],
            ], 422);
        }

        $opname = DB::transaction(function () use ($items, $request) {
            $storeUid = StoreContext::uid();
            $opname = StockOpname::create([
                'store_uid' => $storeUid,
                'nomor_opname' => $this->generateNomorOpname(),
                'catatan' => 'Import dari file Excel',
                'status' => 'draft',
                'user_uid' => $request->user()->uid,
            ]);

            $now = now();
            $records = [];
            foreach ($items as $item) {
                $records[] = [
                    'uid' => (string) Str::uuid(),
                    'store_uid' => $storeUid,
                    'stock_opname_uid' => $opname->uid,
                    'product_uid' => $item['product_uid'],
                    'brand_uid' => $item['brand_uid'] ?? null,
                    'category_uid' => $item['category_uid'] ?? null,
                    'stok_sistem' => $item['stok_sistem'],
                    'stok_fisik' => $item['stok_fisik'],
                    'selisih' => $item['selisih'],
                    'alasan' => $item['alasan'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($records, 1000) as $chunk) {
                DB::table('stock_opname_items')->insert($chunk);
            }

            return $opname;
        });

        ActivityLog::log(
            'import_opname_draft',
            "Draft stock opname '{$opname->nomor_opname}' was imported from Excel with " . count($items) . " items.",
            $opname,
            ['new' => ['total_imported' => count($items), 'total_skipped' => count($parse['skipped'])]]
        );

        return $this->responseSuccess([
            'uid' => $opname->uid,
            'nomor_opname' => $opname->nomor_opname,
            'status' => $opname->status,
            'total_imported' => count($items),
            'total_skipped' => count($parse['skipped']),
            'skipped' => $parse['skipped'],
        ], 'Draft stock opname berhasil dibuat dari file Excel.', 201);
    }

    public function importItems(Request $request, string $opname_uid): JsonResponse
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', '300');

        $opname = StockOpname::find($opname_uid);

        if (!$opname) {
            return response()->json(['message' => 'Data stock opname tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($opname);

        if ($opname->status !== 'draft') {
            return response()->json(['message' => 'Hanya draft stock opname yang item-nya dapat diimpor dari file Excel.'], 422);
        }

        $parse = $this->parseImportFile($request);
        if ($parse['error']) {
            return $parse['error'];
        }

        $items = $this->matchImportProducts($parse['parsed'], $parse['skipped']);

        if (empty($items)) {
            return response()->json([
                'message' => 'Tidak ada barcode yang cocok dengan produk di database.',
                'skipped' => $parse['skipped'],
            ], 422);
        }

        DB::transaction(function () use ($opname, $items) {
            $opname->items()->delete();

            $storeUid = StoreContext::uid();
            $now = now();
            $records = [];
            foreach ($items as $item) {
                $records[] = [
                    'uid' => (string) Str::uuid(),
                    'store_uid' => $storeUid,
                    'stock_opname_uid' => $opname->uid,
                    'product_uid' => $item['product_uid'],
                    'brand_uid' => $item['brand_uid'] ?? null,
                    'category_uid' => $item['category_uid'] ?? null,
                    'stok_sistem' => $item['stok_sistem'],
                    'stok_fisik' => $item['stok_fisik'],
                    'selisih' => $item['selisih'],
                    'alasan' => $item['alasan'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($records, 1000) as $chunk) {
                DB::table('stock_opname_items')->insert($chunk);
            }
        });

        ActivityLog::log(
            'import_opname_items',
            "Items for stock opname '{$opname->nomor_opname}' were imported from Excel (" . count($items) . " items).",
            $opname,
            ['new' => ['total_imported' => count($items), 'total_skipped' => count($parse['skipped'])]]
        );

        return $this->responseSuccess([
            'uid' => $opname->uid,
            'nomor_opname' => $opname->nomor_opname,
            'status' => $opname->fresh()->status,
            'total_imported' => count($items),
            'total_skipped' => count($parse['skipped']),
            'skipped' => $parse['skipped'],
        ], 'Item stock opname berhasil diperbarui dari file Excel.');
    }

    /**
     * Validasi upload + guardrail format template, lalu parse baris valid.
     * Return: ['error' => ?JsonResponse, 'parsed' => array, 'skipped' => array]
     */
    private function parseImportFile(Request $request): array
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ]);

        $noError = fn (array $parsed, array $skipped) => [
            'error' => null, 'parsed' => $parsed, 'skipped' => $skipped,
        ];

        $expectedHeader = ['NO', 'KATEGORI', 'BARCODE', 'NAMA PRODUK', 'SISTEM', 'FISIK'];

        try {
            $reader = IOFactory::createReaderForFile($request->file('file')->getPathname());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($request->file('file')->getPathname());
        } catch (\Throwable $e) {
            return ['error' => response()->json(['message' => 'File tidak dapat dibaca sebagai XLSX yang valid.'], 422), 'parsed' => [], 'skipped' => []];
        }

        // Kalkulasi formula diaktifkan (parameter kedua = true) agar formula Excel (seperti =E2+1)
        // dievaluasi menjadi nilai numerik hasil kalkulasi, bukan string rumus mentah.
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);

        // Guardrail format: header baris pertama harus persis mengikuti template.
        $header = array_map(
            fn ($h) => strtoupper(trim((string) $h)),
            array_slice($rows[0] ?? [], 0, 6)
        );

        if ($header !== $expectedHeader) {
            return ['error' => response()->json([
                'message' => 'Format file tidak sesuai template lembar stock opname.',
                'expected' => $expectedHeader,
                'found' => array_values(array_slice($rows[0] ?? [], 0, 6)),
            ], 422), 'parsed' => [], 'skipped' => []];
        }

        // Parse baris data: hanya baris dengan barcode & nilai FISIK valid.
        $parsed = [];
        $skipped = [];
        foreach (array_slice($rows, 1) as $index => $row) {
            $lineNumber = $index + 2;
            $barcode = trim((string) ($row[2] ?? ''));
            $fisikRaw = $row[5] ?? null;

            if ($barcode === '' || $barcode === '-') {
                continue; // baris kosong atau produk tanpa barcode
            }

            $rawStr = is_string($fisikRaw) ? trim($fisikRaw) : ($fisikRaw === null ? '' : (string) $fisikRaw);
            if ($fisikRaw === null || $rawStr === '' || $rawStr === '-') {
                $fisik = 0.0;
            } else {
                $normalized = str_replace(',', '.', $rawStr);
                if (!is_numeric($normalized) || (float) $normalized < 0) {
                    $skipped[] = ['row' => $lineNumber, 'barcode' => $barcode, 'reason' => 'Nilai FISIK harus berupa angka >= 0.'];
                    continue;
                }
                $fisik = (float) $normalized;
            }

            $parsed[] = ['row' => $lineNumber, 'barcode' => $barcode, 'stok_fisik' => $fisik];
        }

        // Guardrail duplikat barcode dalam file: hanya entri pertama yang dipakai.
        $seenBarcodes = [];
        $unique = [];
        foreach ($parsed as $entry) {
            if (isset($seenBarcodes[$entry['barcode']])) {
                $skipped[] = ['row' => $entry['row'], 'barcode' => $entry['barcode'], 'reason' => 'Barcode duplikat dalam file, hanya entri pertama yang dipakai.'];
                continue;
            }
            $seenBarcodes[$entry['barcode']] = true;
            $unique[] = $entry;
        }
        $parsed = $unique;

        if (empty($parsed)) {
            return ['error' => response()->json([
                'message' => 'Tidak ada baris valid untuk diimport. Pastikan kolom BARCODE dan FISIK terisi.',
                'skipped' => $skipped,
            ], 422), 'parsed' => [], 'skipped' => $skipped];
        }

        return $noError($parsed, $skipped);
    }

    /**
     * Cocokkan hasil parse dengan produk via barcode.
     * Barcode tak dikenal ditambahkan ke $skipped (by reference).
     */
    private function matchImportProducts(array $parsed, array &$skipped): array
    {
        $barcodes = array_column($parsed, 'barcode');
        $storeUid = StoreContext::uid();
        $multistore = StoreContext::enabled();

        $products = collect();
        foreach (array_chunk($barcodes, 2000) as $chunkBarcodes) {
            $query = Product::query()
                ->whereIn('products.barcode', $chunkBarcodes)
                ->whereNull('products.archived_at')
                ->select([
                    'products.uid',
                    'products.barcode',
                    'products.brand_uid',
                    'products.category_uid',
                ]);

            if ($multistore && $storeUid) {
                $query->leftJoin('product_stores', function ($join) use ($storeUid) {
                    $join->on('product_stores.product_uid', '=', 'products.uid')
                        ->where('product_stores.store_uid', '=', $storeUid);
                });
                $query->addSelect([
                    DB::raw('COALESCE(product_stores.stok, products.stok, 0) as stok_sistem'),
                ]);
            } else {
                $query->addSelect([
                    DB::raw('COALESCE(products.stok, 0) as stok_sistem'),
                ]);
            }

            $chunkProducts = $query->get();
            $products = $products->concat($chunkProducts);
        }
        $products = $products->keyBy('barcode');

        $items = [];
        foreach ($parsed as $entry) {
            $product = $products->get($entry['barcode']);

            if (!$product) {
                $skipped[] = ['row' => $entry['row'], 'barcode' => $entry['barcode'], 'reason' => 'Barcode tidak ditemukan di database.'];
                continue;
            }

            $stokSistem = (float) ($product->stok_sistem ?? 0);

            $items[] = [
                'product_uid' => $product->uid,
                'brand_uid' => $product->brand_uid,
                'category_uid' => $product->category_uid,
                'stok_sistem' => $stokSistem,
                'stok_fisik' => $entry['stok_fisik'],
                'selisih' => $entry['stok_fisik'] - $stokSistem,
            ];
        }

        return $items;
    }

    private function generateNomorOpname(): string
    {
        do {
            $number = 'OPN-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (StockOpname::withoutGlobalScopes()->where('nomor_opname', $number)->exists());

        return $number;
    }
}
