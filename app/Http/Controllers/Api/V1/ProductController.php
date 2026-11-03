<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\ProductExport;
use App\Exports\ProductTemplate;
use App\Http\Controllers\Controller;
use App\Imports\ProductImport;
use App\Jobs\FinishProductImport;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductImportJob;
use App\Models\ProductPriceLog;
use App\Models\ProductStore;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturnItem;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\StockOpnameItem;
use App\Models\StockReceivingItem;
use App\Models\StockTransferItem;
use App\Services\BarcodeGenerator;
use App\Support\AppProfile;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

class ProductController extends Controller
{
    /**
     * Fast cursor-based sync endpoint untuk offline catalog sync.
     *
     * Keyset pagination di (updated_at, uid) — tanpa COUNT, tanpa OFFSET,
     * jadi halaman dalam tetap O(1). Hanya kolom yang dibutuhkan checkout
     * yang dikirim (tanpa relasi category/brand/createdBy, tanpa image_url).
     */
    public function sync(Request $request): JsonResponse
    {
        $multistore = StoreContext::enabled();
        $storeUid = $multistore ? StoreContext::uid() : null;

        $limit = min((int) $request->input('limit', 1000), 2000);

        $query = Product::query()
            ->select([
                'products.uid',
                'products.nama',
                'products.merek',
                'products.barcode',
                'products.status',
                'products.is_jasa',
                'products.is_raw_material',
                'products.category_uid',
                'products.brand_uid',
            ])
            ->with(['category:uid,nama', 'brand:uid,nama']);

        if ($multistore && $storeUid) {
            $query->join('product_stores', function ($join) use ($storeUid) {
                $join->on('product_stores.product_uid', '=', 'products.uid')
                    ->where('product_stores.store_uid', '=', $storeUid);
            });
            // Harga/stok/updated_at per store — konsisten dengan index() yang
            // me-override nilai master dari product_stores. updated_at per-toko
            // jadi watermark delta sync benar-benar per store (stok berubah →
            // product_stores.updated_at ikut berubah → produk ikut ter-sync).
            $query->addSelect([
                'product_stores.stok as stok',
                'product_stores.harga_jual as harga_jual',
                'product_stores.harga_beli as harga_beli',
                'product_stores.harga_beli_avg as harga_beli_avg',
                'product_stores.harga_grosir as harga_grosir',
                'product_stores.min_qty_grosir as min_qty_grosir',
                'product_stores.is_grosir as is_grosir',
                'product_stores.margin as margin',
                'product_stores.updated_at as updated_at',
            ]);
        } else {
            $query->addSelect([
                'products.stok',
                'products.harga_jual',
                'products.harga_beli',
                'products.harga_beli_avg',
                'products.harga_grosir',
                'products.min_qty_grosir',
                'products.is_grosir',
                'products.margin',
                'products.updated_at',
            ]);
        }

        if (! $request->boolean('include_archived')) {
            $query->where('products.status', '!=', 'archived');
        }

        if ($request->user() && $request->user()->hasRole('kasir')) {
            $query->where('products.status', 'active');
            // Raw materials are never sold at the cashier, so exclude them from the
            // offline catalog sync (keeps the kasir IndexedDB clean).
            $query->where('products.is_raw_material', false);
        }

        // Incremental watermark (>= supaya item dengan timestamp sama ikut ter-fetch).
        // Normalisasi ke timezone app: DB menyimpan timestamp tanpa tz di app timezone,
        // sementara input bisa ISO UTC (Z) — tanpa konversi, string compare 7 jam meleset.
        // Multistore: pakai product_stores.updated_at supaya perubahan stok/harga
        // per toko ikut terdeteksi oleh delta sync.
        $updatedAtCol = ($multistore && $storeUid) ? 'product_stores.updated_at' : 'products.updated_at';

        if ($request->filled('updated_after')) {
            try {
                $updatedAfter = Carbon::parse($request->string('updated_after'))
                    ->setTimezone(config('app.timezone'));
                $query->where($updatedAtCol, '>=', $updatedAfter);
            } catch (Throwable) {
                // watermark tidak valid → abaikan filter
            }
        }

        // Keyset cursor: lanjut dari item terakhir halaman sebelumnya.
        $afterTs = $request->input('after_ts');
        $afterUid = $request->input('after_uid');
        if ($afterTs && $afterUid) {
            try {
                $afterTs = Carbon::parse($afterTs)->setTimezone(config('app.timezone'));
            } catch (Throwable) {
                $afterTs = null;
            }
        }
        if ($afterTs && $afterUid) {
            $query->where(function ($q) use ($afterTs, $afterUid, $updatedAtCol) {
                $q->where($updatedAtCol, '>', $afterTs)
                    ->orWhere(function ($q2) use ($afterTs, $afterUid, $updatedAtCol) {
                        $q2->where($updatedAtCol, '=', $afterTs)
                            ->where('products.uid', '>', $afterUid);
                    });
            });
        }

        $query->orderBy($updatedAtCol, 'asc')->orderBy('products.uid', 'asc');

        // +1 row untuk deteksi has_more tanpa query tambahan.
        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $items = $hasMore ? $rows->take($limit) : $rows;

        $batchesByProduct = collect();
        if (AppProfile::isPharmacy()) {
            $effectiveStoreUid = (StoreContext::enabled() && StoreContext::uid())
                ? StoreContext::uid()
                : ($request->header('X-Store-UID') ?? $request->user()?->store_uid ?? $request->user()?->stores()->first()?->uid);

            if ($effectiveStoreUid && $items->isNotEmpty()) {
                $productUids = $items->pluck('uid')->all();
                $batchesByProduct = ProductBatch::query()
                    ->where('store_uid', $effectiveStoreUid)
                    ->whereIn('product_uid', $productUids)
                    ->active()
                    ->fefo()
                    ->get()
                    ->groupBy('product_uid');
            }
        }

        $last = $items->last();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items->map(fn (Product $p) => [
                    'uid' => $p->uid,
                    'nama' => $p->nama,
                    'merek' => $p->merek,
                    'barcode' => $p->barcode,
                    'stok' => (int) ($p->stok ?? 0),
                    'harga' => (int) $p->harga_jual,
                    'harga_jual' => (int) $p->harga_jual,
                    'harga_beli' => (int) $p->harga_beli,
                    'harga_beli_avg' => (int) $p->harga_beli_avg,
                    'harga_grosir' => (int) $p->harga_grosir,
                    'min_qty_grosir' => (int) $p->min_qty_grosir,
                    'is_grosir' => (bool) $p->is_grosir,
                    'margin' => (float) $p->margin,
                    'status' => $p->status,
                    'is_jasa' => (bool) $p->is_jasa,
                    'is_raw_material' => (bool) $p->is_raw_material,
                    'category_uid' => $p->category_uid,
                    'brand_uid' => $p->brand_uid,
                    'category' => $p->category
                        ? ['uid' => $p->category->uid, 'nama' => $p->category->nama]
                        : null,
                    'brand' => $p->brand
                        ? ['uid' => $p->brand->uid, 'nama' => $p->brand->nama]
                        : null,
                    'batches' => AppProfile::isPharmacy()
                        ? $batchesByProduct->get($p->uid, collect())->map(fn ($b) => [
                            'id_batch' => $b->uid,
                            'batch_uid' => $b->uid,
                            'batch_number' => $b->batch_number,
                            'qty_batch' => (float) $b->current_stock,
                            'current_stock' => (float) $b->current_stock,
                            'tanggal_terima' => $b->created_at ? $b->created_at->format('Y-m-d') : null,
                            'tanggal_kedaluarsa' => $b->expired_date ? $b->expired_date->format('Y-m-d') : null,
                            'expired_date' => $b->expired_date ? $b->expired_date->format('Y-m-d') : null,
                        ])->values()->all()
                        : null,
                    'updated_at' => $p->updated_at?->toISOString(),
                ])->values(),
                'next_after_ts' => $last?->updated_at?->toISOString(),
                'next_after_uid' => $last?->uid,
                'has_more' => $hasMore,
            ],
        ]);
    }

    private function countRows(string $fullPath): int
    {
        $reader = IOFactory::createReaderForFile($fullPath);
        $info = $reader->listWorksheetInfo($fullPath);

        return (int) ($info[0]['totalRows'] ?? 0);
    }

    public function index(Request $request): JsonResponse
    {
        // Eager load category and brand relations
        $multistore = StoreContext::enabled();
        $storeUid = $multistore ? StoreContext::uid() : null;

        $query = Product::query()->with(['category', 'brand', 'createdByUser:uid,name', 'createdByToko:uid,nama']);

        if ($multistore && $storeUid) {
            $query->whereHas('productStores', fn ($q) => $q->where('store_uid', $storeUid));
            $query->with(['productStores' => fn ($q) => $q->where('store_uid', $storeUid)]);
        }

        // Archived products are hidden from normal lists unless explicitly requested.
        if (! $request->boolean('include_archived')) {
            $query->where('status', '!=', 'archived');
        }

        // Kasir can only see active products
        if ($request->user() && $request->user()->hasRole('kasir')) {
            $query->where('status', 'active');
        }

        // Support filtering by category_uid and brand_uid
        if ($request->filled('category_uid')) {
            $query->where('category_uid', $request->input('category_uid'));
        }

        if ($request->has('is_jasa')) {
            $query->where('is_jasa', $request->boolean('is_jasa'));
        }

        if ($request->has('is_raw_material')) {
            $query->where('is_raw_material', $request->boolean('is_raw_material'));
        }

        if ($request->has('has_bom')) {
            $request->boolean('has_bom')
                ? $query->whereHas('boms')
                : $query->whereDoesntHave('boms');
        }

        if ($request->filled('brand_uid')) {
            $query->where('brand_uid', $request->input('brand_uid'));
        }

        // Support both 'search' and 'q'
        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $words = array_filter(explode(' ', $keyword));

            $query->where(function ($query) use ($words, $keyword) {
                // Group 1: Every individual word must exist in the product's nama
                $query->where(function ($q) use ($words) {
                    foreach ($words as $word) {
                        $q->where('nama', 'ilike', "%{$word}%");
                    }
                });

                // Group 2: Or it can be an exact barcode match
                $query->orWhere('barcode', 'ilike', "%{$keyword}%");
            });
        }

        if ($request->boolean('low_stock')) {
            if ($multistore && $storeUid) {
                $query->whereHas('productStores', fn ($q) => $q->where('store_uid', $storeUid)->where('stok', '<=', 5));
            } else {
                $query->where('stok', '<=', 5);
            }
        }

        // Incremental sync (offline): hanya produk yang diubah sejak updated_after.
        // Pakai >= supaya item dengan timestamp sama dengan watermark ikut ter-fetch
        // (bulkPut idempotent, duplikat aman). Tiebreaker uid agar pagination stabil.
        // Multistore: filter di product_stores.updated_at (per toko), bukan products.
        $isIncremental = $request->filled('updated_after');
        if ($isIncremental) {
            try {
                $updatedAfter = Carbon::parse($request->string('updated_after'));
                if ($multistore && $storeUid) {
                    $query->whereHas('productStores', fn ($q) => $q
                        ->where('store_uid', $storeUid)
                        ->where('updated_at', '>=', $updatedAfter));
                } else {
                    $query->where('updated_at', '>=', $updatedAfter);
                }
            } catch (Throwable) {
                $isIncremental = false;
            }
        }

        // Sorting
        if ($isIncremental) {
            $query->orderBy('updated_at', 'asc')->orderBy('uid', 'asc');
        } else {
            $sortMap = [
                'nama' => 'nama',
                'name' => 'nama',
                'barcode' => 'barcode',
                'sku' => 'barcode',
                'merek' => 'merek',
                'brand' => 'merek',
                'harga' => 'harga_jual',
                'harga_jual' => 'harga_jual',
                'harga_beli' => 'harga_beli',
                'margin' => 'margin',
                'stok' => 'stok',
                'stock' => 'stok',
                'created_at' => 'created_at',
                'updated_at' => 'updated_at',
            ];

            $rawSortBy = (string) $request->input('sort_by', 'nama');
            $sortBy = $sortMap[$rawSortBy] ?? 'nama';
            $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';

            // Multistore: stok, harga_jual, harga_beli, margin, updated_at adalah kolom per-toko (product_stores)
            $storeSpecificSorts = ['stok', 'harga_jual', 'harga_beli', 'margin', 'updated_at'];
            if ($multistore && $storeUid && in_array($sortBy, $storeSpecificSorts)) {
                $query->orderBy(
                    ProductStore::withoutGlobalScope('store')
                        ->select($sortBy)
                        ->whereColumn('product_stores.product_uid', 'products.uid')
                        ->where('product_stores.store_uid', $storeUid)
                        ->limit(1),
                    $sortOrder
                );
            } else {
                $query->orderBy($sortBy, $sortOrder);
            }
        }

        // Paginate, default to 1000
        $products = $query->paginate($request->integer('per_page', 1000));

        if ($multistore && $storeUid) {
            $products->getCollection()->each(function ($product) {
                $ps = $product->productStores->first();
                if ($ps) {
                    $product->stok = $ps->stok;
                    $product->harga_jual = $ps->harga_jual;
                    $product->harga_beli = $ps->harga_beli;
                    $product->harga_beli_avg = $ps->harga_beli_avg;
                    $product->margin = $ps->margin;
                    $product->is_grosir = $ps->is_grosir;
                    $product->harga_grosir = $ps->harga_grosir;
                    $product->min_qty_grosir = $ps->min_qty_grosir;
                    // updated_at per-toko supaya delta sync konsisten:
                    // produk yang cuma stoknya berubah tetap ketangkep.
                    $product->updated_at = $ps->updated_at;
                }
            });
        }

        return $this->responsePaginated($products);
    }

    // ponytail: catalog global — product master tanpa scope store, untuk manager/admin assign product ke store.
    // Store aktif diambil dari header X-Store-UID via StoreContext (bukan param).
    public function catalog(Request $request): JsonResponse
    {
        $storeUid = StoreContext::uid();

        $query = Product::query()->with(['category', 'brand', 'createdByUser:uid,name', 'createdByToko:uid,nama']);

        // Default: exclude product yang sudah ada di store aktif (header).
        // Pass ?include_assigned=1 untuk lihat semua product master.
        if (! $request->boolean('include_assigned') && $storeUid) {
            $query->whereDoesntHave('productStores', fn ($q) => $q->where('store_uid', $storeUid));
        }

        if (! $request->boolean('include_archived') && $request->input('status') !== 'archived') {
            $query->where('status', '!=', 'archived');
        }

        if ($request->filled('category_uid')) {
            $query->where('category_uid', $request->input('category_uid'));
        }
        if ($request->has('is_jasa')) {
            $query->where('is_jasa', $request->boolean('is_jasa'));
        }
        if ($request->has('is_raw_material')) {
            $query->where('is_raw_material', $request->boolean('is_raw_material'));
        }
        if ($request->has('has_bom')) {
            $request->boolean('has_bom')
                ? $query->whereHas('boms')
                : $query->whereDoesntHave('boms');
        }
        if ($request->filled('brand_uid')) {
            $query->where('brand_uid', $request->input('brand_uid'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $words = array_filter(explode(' ', $keyword));
            $query->where(function ($query) use ($words, $keyword) {
                $query->where(function ($q) use ($words) {
                    foreach ($words as $word) {
                        $q->where('nama', 'ilike', "%{$word}%");
                    }
                });
                $query->orWhere('barcode', 'ilike', "%{$keyword}%");
            });
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSortColumns = ['nama', 'barcode', 'status', 'created_at'];
        if (in_array($sortBy, $allowedSortColumns, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        $products = $query->paginate($request->integer('per_page', 1000));

        return $this->responsePaginated($products);
    }

    /**
     * Fuzzy match product name di katalog master buat deteksi duplikat sebelum create.
     * GET /products/catalog/match?nama=...&threshold=0.8&limit=3
     * Pakai pg_trgm similarity() + soundex (fuzzystrmatch). Threshold default 0.8 (ketat).
     */
    public function matchCatalog(Request $request): JsonResponse
    {
        $request->validate([
            'nama' => 'required|string|min:1',
            'threshold' => 'numeric|between:0,1',
            'limit' => 'integer|between:1,50',
        ]);

        $nama = trim((string) $request->input('nama'));
        $threshold = (float) $request->input('threshold', 0.8);
        $limit = (int) $request->input('limit', 3);

        // ponytail: word_similarity() bandingkan trigram query vs substring kontigu terbaik di target,
        //   jadi "indomi goreng" cocok ke "Indomie Goreng" di "Indomie Goreng Spesial 85g" (0.81 vs similarity 0.46).
        //   similarity() mentrimentum kata tambahan; word_similarity nggak. Ambil max keduanya buat aman.
        //   Upgrade path: kalau perlu phonetic Indonesia lebih akurat, ganti soundex -> metaphone.
        $matches = Product::query()
            ->select('uid', 'nama', 'barcode', 'harga_jual', 'harga_beli', 'category_uid', 'brand_uid')
            ->selectRaw('GREATEST(similarity(nama, ?), word_similarity(?, nama)) AS sim', [$nama, $nama])
            ->with(['category:uid,nama', 'brand:uid,nama'])
            ->where('status', '!=', 'archived')
            ->where(function ($q) use ($nama) {
                $q->whereRaw('nama % ?', [$nama])
                    ->orWhereRaw('soundex(nama) = soundex(?)', [$nama]);
            })
            ->orderByDesc('sim')
            ->limit($limit)
            ->get()
            ->filter(fn ($p) => (float) $p->sim >= $threshold)
            ->map(fn ($p) => [
                'uid' => $p->uid,
                'nama' => $p->nama,
                'barcode' => $p->barcode,
                'harga_jual' => $p->harga_jual,
                'harga_beli' => $p->harga_beli,
                'category' => $p->category?->nama,
                'brand' => $p->brand?->nama,
                'similarity' => round((float) $p->sim, 4),
            ])
            ->values();

        return response()->json([
            'query' => $nama,
            'threshold' => $threshold,
            'matches' => $matches,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_CREATE_PRODUCT, false),
            403,
            'Pembuatan produk di toko cabang tidak diizinkan.'
        );

        $payload = $request->all();
        $isBulk = $payload !== [] && array_is_list($payload);

        $validated = $request->validate($isBulk ? [
            '*.nama' => ['required', 'string', 'max:255', 'distinct', Rule::unique('products', 'nama')->where(fn ($q) => $q->where('status', '!=', 'archived'))],
            '*.merek' => ['nullable', 'string', 'max:255'],
            '*.barcode' => ['nullable', 'string', 'max:50', 'unique:products,barcode'],
            '*.harga' => ['required_without:*.harga_jual', 'nullable', 'integer', 'min:0'],
            '*.harga_jual' => ['required_without:*.harga', 'nullable', 'integer', 'min:0'],
            '*.harga_beli' => ['nullable', 'integer', 'min:0'],
            '*.harga_grosir' => ['nullable', 'integer', 'min:0'],
            '*.min_qty_grosir' => ['nullable', 'integer', 'min:0'],
            '*.is_grosir' => ['nullable', 'boolean'],
            '*.margin' => ['nullable', 'numeric', 'min:0'],
            '*.status' => ['nullable', 'string', Rule::in(['active', 'inactive'])],
            '*.category_uid' => ['nullable', 'string', 'exists:categories,uid'],
            '*.brand_uid' => ['nullable', 'string', 'exists:brands,uid'],
            '*.is_jasa' => ['nullable', 'boolean'],
        ] : [
            'nama' => ['required', 'string', 'max:255', Rule::unique('products', 'nama')->where(fn ($q) => $q->where('status', '!=', 'archived'))],
            'satuan' => ['nullable', 'string', 'max:20'],
            'merek' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:50', 'unique:products,barcode'],
            'harga' => ['required_without:harga_jual', 'nullable', 'integer', 'min:0'],
            'harga_jual' => ['required_without:harga', 'nullable', 'integer', 'min:0'],
            'harga_beli' => ['nullable', 'integer', 'min:0'],
            'harga_grosir' => ['nullable', 'integer', 'min:0'],
            'min_qty_grosir' => ['nullable', 'integer', 'min:0'],
            'is_grosir' => ['nullable', 'boolean'],
            'margin' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive'])],
            'category_uid' => ['nullable', 'string', 'exists:categories,uid'],
            'brand_uid' => ['nullable', 'string', 'exists:brands,uid'],
            'unit_uid' => ['nullable', 'string', 'exists:units,uid'],
            'image' => ['nullable', 'image', 'max:2048'],
            'is_jasa' => ['nullable', 'boolean'],
            'is_raw_material' => ['nullable', 'boolean'],
        ]);

        if ($isBulk) {
            foreach ($validated as &$item) {
                if (empty($item['barcode'])) {
                    $item['barcode'] = Product::generateUniqueBarcode();
                }
            }
            $products = collect($validated)->map(function (array $p) use ($request) {
                $p['created_by_user'] = $request->user()->uid;
                $p['created_by_toko'] = StoreContext::uid();

                return Product::create($p);
            })->values();
        } else {
            if (empty($validated['barcode'])) {
                $validated['barcode'] = Product::generateUniqueBarcode();
            }
            if ($request->hasFile('image')) {
                $path = $request->file('image')->store('products', 'public');
                $validated['image_path'] = $path;
            }
            $validated['created_by_user'] = $request->user()->uid;
            $validated['created_by_toko'] = StoreContext::uid();
            $products = collect([Product::create($validated)]);
        }

        foreach ($products as $p) {
            $p->refresh();
            $p->load(['category', 'brand', 'unit', 'createdByUser:uid,name', 'createdByToko:uid,nama']);
            ActivityLog::log('create_product', "Product '{$p->nama}' was created.", $p, ['new' => $p->toArray()]);
        }

        return $this->responseSuccess(
            $isBulk ? $products : $products->first(),
            'Produk berhasil ditambahkan.',
            201
        );
    }

    public function show(Product $product_uid): JsonResponse
    {
        return $this->responseSuccess($product_uid->load(['category', 'brand', 'unit', 'createdByUser:uid,name', 'createdByToko:uid,nama']), 'Detail produk berhasil dimuat.');
    }

    public function update(Request $request, Product $product_uid): JsonResponse
    {
        Log::info('Product update payload keys: '.implode(', ', array_keys($request->all())));

        $priceFields = ['harga', 'harga_jual', 'harga_beli', 'harga_grosir', 'margin', 'min_qty_grosir', 'is_grosir'];
        if ($request->hasAny($priceFields)) {
            abort_unless(
                AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE, false),
                403,
                'Perubahan harga produk di toko cabang tidak diizinkan.'
            );
        }

        $masterFields = ['nama', 'satuan', 'merek', 'barcode', 'category_uid', 'brand_uid', 'unit_uid', 'image', 'is_jasa', 'is_raw_material', 'status'];
        if ($request->hasAny($masterFields)) {
            abort_unless(
                AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_EDIT_MASTER_DATA, true),
                403,
                'Perubahan data master produk di toko cabang tidak diizinkan.'
            );
        }

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('products', 'nama')->where(fn ($q) => $q->where('status', '!=', 'archived'))->ignore($product_uid->uid, 'uid')],
            'satuan' => ['sometimes', 'nullable', 'string', 'max:20'],
            'merek' => ['nullable', 'string', 'max:255'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('products', 'barcode')->ignore($product_uid->uid, 'uid')],
            'harga' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'harga_jual' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'harga_beli' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'harga_grosir' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'min_qty_grosir' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_grosir' => ['sometimes', 'boolean'],
            'margin' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'required', 'string', Rule::in(['active', 'inactive'])],
            'category_uid' => ['sometimes', 'nullable', 'string', 'exists:categories,uid'],
            'brand_uid' => ['sometimes', 'nullable', 'string', 'exists:brands,uid'],
            'unit_uid' => ['sometimes', 'nullable', 'string', 'exists:units,uid'],
            'image' => ['sometimes', 'nullable', 'image', 'max:2048'],
            'is_jasa' => ['sometimes', 'boolean'],
            'is_raw_material' => ['sometimes', 'boolean'],
        ]);

        Log::info('Validated data: '.json_encode(array_diff_key($validated, ['image' => ''])));

        if ($request->hasFile('image')) {
            // Delete old image file
            if ($product_uid->image_path) {
                Storage::disk('public')->delete($product_uid->image_path);
            }
            $path = $request->file('image')->store('products', 'public');
            $validated['image_path'] = $path;
        }

        $oldData = array_intersect_key($product_uid->getOriginal(), $validated);

        $product_uid->update($validated);

        $changes = $product_uid->getChanges();
        if (empty($changes)) {
            Log::info('Product update produced no changes. Validated: '.json_encode($validated));

            return response()->json([
                'message' => 'Tidak ada perubahan yang disimpan. Field tidak dikenali atau nilainya sama.',
                'status' => 'error',
            ], 422);
        }

        Log::info('Product update changes: '.json_encode($changes));

        ActivityLog::log('update_product', "Product '{$product_uid->nama}' was updated.", $product_uid, [
            'old' => array_intersect_key($oldData, $changes),
            'new' => $changes,
        ]);

        // Harga per-toko via PUT /products/{uid}/stores/{store_uid}. PATCH ini cuma update master.
        return $this->responseSuccess($product_uid->refresh()->load(['category', 'brand', 'unit', 'createdByUser:uid,name', 'createdByToko:uid,nama']), 'Produk berhasil diperbarui.');
    }

    public function destroy(Product $product_uid): JsonResponse
    {
        // Archive instead of deleting: historical records (sales, purchases,
        // stock movements, stock transfers, opnames) keep a valid product_uid
        // reference and the archived name stays reusable for new products.
        $usageChecks = [
            'item penjualan' => SaleItem::where('product_uid', $product_uid->uid)->exists(),
            'item purchase order' => PurchaseOrderItem::where('product_uid', $product_uid->uid)->exists(),
            'item penerimaan stok' => StockReceivingItem::where('product_uid', $product_uid->uid)->exists(),
            'item retur pembelian' => PurchaseReturnItem::where('product_uid', $product_uid->uid)->exists(),
            'mutasi stok' => StockMovement::where('product_uid', $product_uid->uid)->exists(),
            'item stok opname' => StockOpnameItem::where('product_uid', $product_uid->uid)->exists(),
            'item transfer stok' => StockTransferItem::where('product_uid', $product_uid->uid)->exists(),
        ];

        $usedIn = array_keys(array_filter($usageChecks));
        $productName = $product_uid->nama;
        $oldData = $product_uid->toArray();

        // Null the barcode to free the unique value for reuse, but preserve
        // it in archived_barcode.
        $oldBarcode = $product_uid->getOriginal('barcode');

        $product_uid->fill([
            'status' => 'archived',
            'archived_barcode' => $oldBarcode,
            'barcode' => null,
            'archived_at' => now(),
        ])->save();

        // Archive the per-store pivot rows too, so store assignments keep the
        // record but no longer surface as active inventory.
        ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product_uid->uid)
            ->update(['status' => 'archived']);

        $product_uid->refresh();

        ActivityLog::log('archive_product', "Product '{$productName}' was archived.".($usedIn ? ' Used in: '.implode(', ', $usedIn).'.' : ''), $product_uid, [
            'old' => $oldData,
            'new' => $product_uid->toArray(),
        ]);

        return $this->responseSuccess($product_uid->load(['category', 'brand', 'createdByUser:uid,name', 'createdByToko:uid,nama']), 'Produk berhasil diarsipkan.');
    }

    public function unarchive(Request $request, Product $product_uid): JsonResponse
    {
        if ($product_uid->status !== 'archived') {
            return $this->responseError('Produk tidak dalam status diarsipkan.', 422);
        }

        $oldData = $product_uid->toArray();
        $targetBarcode = $request->input('barcode') ?? $product_uid->archived_barcode;

        // Verify barcode uniqueness if targetBarcode is present
        if (!empty($targetBarcode)) {
            $conflict = Product::where('barcode', $targetBarcode)
                ->where('uid', '!=', $product_uid->uid)
                ->first();

            if ($conflict) {
                return $this->responseError("Barcode '{$targetBarcode}' sudah digunakan oleh produk lain ({$conflict->nama}). Masukkan barcode baru.", 422);
            }
        }

        $product_uid->fill([
            'status' => 'active',
            'barcode' => $targetBarcode ?: null,
            'archived_barcode' => null,
            'archived_at' => null,
        ])->save();

        // Reactivate the per-store pivot rows too
        ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product_uid->uid)
            ->where('status', 'archived')
            ->update(['status' => 'active']);

        $product_uid->refresh();

        ActivityLog::log('unarchive_product', "Product '{$product_uid->nama}' was unarchived and activated.", $product_uid, [
            'old' => $oldData,
            'new' => $product_uid->toArray(),
        ]);

        return $this->responseSuccess($product_uid->load(['category', 'brand', 'createdByUser:uid,name', 'createdByToko:uid,nama']), 'Produk berhasil diaktifkan kembali (unarchive).');
    }

    public function changeStatus(Request $request, Product $product_uid): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['active', 'inactive'])],
        ]);

        $oldStatus = $product_uid->status;

        $product_uid->update(['status' => $validated['status']]);

        ActivityLog::log('change_product_status', "Product '{$product_uid->nama}' status changed to '{$validated['status']}'.", $product_uid, [
            'old' => ['status' => $oldStatus],
            'new' => ['status' => $validated['status']],
        ]);

        return $this->responseSuccess($product_uid->load(['category', 'brand', 'createdByUser:uid,name', 'createdByToko:uid,nama']), 'Status produk berhasil diperbarui.');
    }

    public function showByBarcode(string $barcode, Request $request): JsonResponse
    {
        $keyword = strtolower($barcode);
        $multistore = StoreContext::enabled();
        $storeUid = $multistore ? StoreContext::uid() : null;

        // ?global=1 dipakai konteks global (mis. katalog Sales Supplier):
        // cari di SEMUA produk master, tanpa filter store.
        $global = $request->boolean('global');
        $hasBom = $request->has('has_bom') ? $request->boolean('has_bom') : null;

        // Try exact barcode match first. Archived products have barcode nulled,
        // but keep the explicit archived filter for safety/backfilled data.
        $exactQuery = Product::with(['category', 'brand', 'productStores', 'createdByUser:uid,name', 'createdByToko:uid,nama'])
            ->where('status', '!=', 'archived')
            ->where('barcode', $barcode);

        if ($multistore && $storeUid && ! $global) {
            $exactQuery->whereHas('productStores', fn ($q) => $q->where('store_uid', $storeUid));
        }

        if ($hasBom !== null) {
            $hasBom ? $exactQuery->whereHas('boms') : $exactQuery->whereDoesntHave('boms');
        }

        $exactProduct = $exactQuery->first();

        if ($exactProduct) {
            // Rejection if cashier views inactive product
            if ($request->user() && $request->user()->hasRole('kasir')) {
                if ($exactProduct->status !== 'active') {
                    return response()->json(['message' => 'Produk tidak aktif.'], 403);
                }
                // Raw materials cannot be sold at the cashier.
                if ($exactProduct->is_raw_material) {
                    return response()->json(['message' => 'Bahan baku tidak dijual.'], 403);
                }
            }
            $products = collect([$exactProduct]);
        } else {
            // Otherwise search partial barcode or name
            $query = Product::query()
                ->with(['category', 'brand', 'productStores'])
                ->where('status', '!=', 'archived');

            if ($multistore && $storeUid && ! $global) {
                $query->whereHas('productStores', fn ($q) => $q->where('store_uid', $storeUid));
            }

            if ($hasBom !== null) {
                $hasBom ? $query->whereHas('boms') : $query->whereDoesntHave('boms');
            }

            // Kasir can only see active, sellable products in search
            if ($request->user() && $request->user()->hasRole('kasir')) {
                $query->where('status', 'active');
                $query->where('is_raw_material', false);
            }

            $products = $query->where(function ($q) use ($keyword) {
                $q->whereRaw('LOWER(barcode) LIKE ?', ["%{$keyword}%"])
                    ->orWhereRaw('LOWER(nama) LIKE ?', ["%{$keyword}%"]);
            })
                ->limit(10)
                ->get();
        }

        if ($products->isEmpty()) {
            return response()->json(['message' => 'Produk dengan barcode tersebut tidak ditemukan.'], 404);
        }

        if ($request->has('is_raw_material')) {
            $isRawMaterial = $request->boolean('is_raw_material');
            $products = $products->filter(fn ($p) => (bool) $p->is_raw_material === $isRawMaterial)->values();
        }

        if ($request->has('is_jasa')) {
            $isJasa = $request->boolean('is_jasa');
            $products = $products->filter(fn ($p) => (bool) $p->is_jasa === $isJasa)->values();
        }

        if ($products->isEmpty()) {
            return response()->json(['message' => 'Produk dengan kriteria tersebut tidak ditemukan.'], 404);
        }

        if (StoreContext::enabled()) {
            $storeUid = StoreContext::uid();
            $products->each(function ($product) use ($storeUid) {
                $ps = $product->productStores->where('store_uid', $storeUid)->first();
                if ($ps) {
                    $product->stok = $ps->stok;
                    $product->harga_jual = $ps->harga_jual;
                    $product->harga_beli = $ps->harga_beli;
                    $product->harga_beli_avg = $ps->harga_beli_avg;
                    $product->margin = $ps->margin;
                    $product->is_grosir = $ps->is_grosir;
                    $product->harga_grosir = $ps->harga_grosir;
                    $product->min_qty_grosir = $ps->min_qty_grosir;
                }
            });
        }

        if (AppProfile::isPharmacy()) {
            $storeUid = (StoreContext::enabled() && StoreContext::uid())
                ? StoreContext::uid()
                : ($request->header('X-Store-UID') ?? $request->user()?->store_uid ?? $request->user()?->stores()->first()?->uid);

            if ($storeUid) {
                $productUids = $products->pluck('uid')->all();
                $batchesByProduct = ProductBatch::query()
                    ->where('store_uid', $storeUid)
                    ->whereIn('product_uid', $productUids)
                    ->active()
                    ->fefo()
                    ->get()
                    ->groupBy('product_uid');

                $products->each(function ($product) use ($batchesByProduct) {
                    $batches = $batchesByProduct->get($product->uid, collect());
                    $product->batches = $batches->map(function ($batch) {
                        return [
                            'id_batch' => $batch->uid,
                            'batch_uid' => $batch->uid,
                            'batch_number' => $batch->batch_number,
                            'qty_batch' => (float) $batch->current_stock,
                            'current_stock' => (float) $batch->current_stock,
                            'tanggal_terima' => $batch->created_at ? $batch->created_at->format('Y-m-d') : null,
                            'tanggal_kedaluarsa' => $batch->expired_date ? $batch->expired_date->format('Y-m-d') : null,
                            'expired_date' => $batch->expired_date ? $batch->expired_date->format('Y-m-d') : null,
                        ];
                    })->values();
                });
            }
        }

        return $this->responseSuccess($products, 'Produk berhasil ditemukan.');
    }

    /**
     * Print standard grid of barcodes for a single product.
     */
    public function printBarcode(Request $request, string $product_uid)
    {
        $product = Product::with('brand')->find($product_uid);
        if (! $product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $qty = $request->integer('quantity', 30); // Default to full sheet (30 labels)

        // Force generate barcode if somehow empty
        $barcodeText = $product->barcode ?: Product::generateUniqueBarcode();
        if (! $product->barcode) {
            $product->update(['barcode' => $barcodeText]);
        }

        // Render barcode SVG using our service
        $svg = BarcodeGenerator::getSvg($barcodeText, 40, 2);

        $labels = [];
        $hargaJual = (int) $product->stockPriceRecord(StoreContext::uid())->harga_jual;
        for ($i = 0; $i < $qty; $i++) {
            $labels[] = [
                'nama' => $product->nama,
                'barcode' => $barcodeText,
                'svg' => $svg,
                'harga' => $product->harga,
                'brand' => $product->brand?->nama ?: $product->merek ?: \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Mitrasova POS'),
            ];
        }

        return view('barcode-print', compact('labels'));
    }

    /**
     * Print grid of barcodes for multiple products in bulk.
     */
    public function printBarcodesBulk(Request $request)
    {
        $productsInput = $request->input('products');
        if (is_string($productsInput)) {
            $productsInput = json_decode($productsInput, true);
        }

        if (empty($productsInput) || ! is_array($productsInput)) {
            return response()->json(['message' => 'Input produk tidak valid.'], 422);
        }

        $labels = [];

        $productIds = [];
        foreach ($productsInput as $item) {
            $productId = $item['uid'] ?? $item['id'] ?? null;
            if ($productId) {
                $productIds[] = $productId;
            }
        }

        $products = Product::with('brand')->whereIn('uid', $productIds)->get()->keyBy('uid');

        foreach ($productsInput as $item) {
            $productId = $item['uid'] ?? $item['id'] ?? null;
            $qty = $item['quantity'] ?? 1;

            if (! $productId) {
                continue;
            }

            $product = $products->get($productId);
            if (! $product) {
                continue;
            }

            $barcodeText = $product->barcode ?: Product::generateUniqueBarcode();
            if (! $product->barcode) {
                $product->update(['barcode' => $barcodeText]);
            }

            $svg = BarcodeGenerator::getSvg($barcodeText, 40, 2);
            $hargaJual = (int) $product->stockPriceRecord(StoreContext::uid())->harga_jual;

            for ($i = 0; $i < $qty; $i++) {
                $labels[] = [
                    'nama' => $product->nama,
                    'barcode' => $barcodeText,
                    'svg' => $svg,
                    'harga' => $product->harga,
                    'brand' => $product->brand?->nama ?: $product->merek ?: \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Mitrasova POS'),
                ];
            }
        }

        if (empty($labels)) {
            return response()->json(['message' => 'Tidak ada label barcode yang dapat dicetak.'], 422);
        }

        return view('barcode-print', compact('labels'));
    }

    public function allPriceLogs(Request $request): JsonResponse
    {
        $query = ProductPriceLog::query()->with(['product', 'user']);

        if ($request->filled('product_uid')) {
            $query->where('product_uid', $request->input('product_uid'));
        }

        if ($request->filled('user_uid')) {
            $query->where('user_uid', $request->input('user_uid'));
        }

        if ($request->filled('sumber')) {
            $query->where('sumber', $request->string('sumber'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->string('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->string('end_date'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->whereHas('product', function ($q) use ($keyword) {
                $q->where('nama', 'ilike', "%{$keyword}%");
            });
        }

        $logs = $query->orderBy('created_at', 'desc')->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($logs);
    }

    public function itemPriceLogs(string $product_uid, Request $request): JsonResponse
    {
        $product = Product::find($product_uid);
        if (! $product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $logs = ProductPriceLog::where('product_uid', $product_uid)
            ->with(['user'])
            ->orderBy('created_at', 'desc')
            ->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($logs);
    }

    public function exportDataProduct()
    {
        return Excel::download(new ProductExport, 'daftar-produk.xlsx');
    }

    public function templateDataProduct()
    {
        return Excel::download(new ProductTemplate, 'template-produk.xlsx');
    }

    public function importTemplate(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv'],
        ]);

        $disk = 'local';
        $file = $request->file('file');

        $path = $file->store('imports', $disk);

        $fullPath = Storage::disk($disk)->path($path);

        if (! file_exists($fullPath)) {
            return response()->json([
                'message' => 'File gagal disimpan.',
                'path' => $path,
                'full_path' => $fullPath,
            ], 500);
        }

        $totalRows = $this->countRows($fullPath);

        $importJob = ProductImportJob::create([
            'user_uid' => auth()->id(),
            'file_name' => $file->getClientOriginalName(),
            'total_rows' => max($totalRows - 1, 0),
            'processed_rows' => 0,
            'imported_rows' => 0,
            'skipped_rows' => 0,
            'status' => 'pending',
            'error_message' => null,
        ]);

        try {
            $import = (new ProductImport($importJob->uid))
                ->queue($path, $disk)
                ->allOnQueue('importMasterProducts');

            // Chain FinishProductImport untuk finalisasi setelah semua chunk selesai
            $import->chain([
                new FinishProductImport($importJob->uid),
            ]);
        } catch (Throwable $e) {
            $importJob->update([
                'status' => 'failed',
                'error_message' => Str::limit($e->getMessage(), 1000),
            ]);

            report($e);

            return response()->json([
                'message' => 'Import gagal dimulai.',
                'import_uid' => $importJob->uid,
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Import sedang diproses.',
            'import_uid' => $importJob->uid,
        ]);
    }

    public function progress(ProductImportJob $import)
    {
        $percent = 0;

        if ($import->status === 'completed') {
            $percent = 100;
        } elseif ($import->total_rows > 0) {
            $percent = round(($import->processed_rows / $import->total_rows) * 100, 2);
            $percent = min($percent, 100);
        }

        return response()->json([
            'uid' => $import->uid,
            'status' => $import->status,
            'total_rows' => $import->total_rows,
            'processed_rows' => $import->processed_rows,
            'imported_rows' => $import->imported_rows,
            'skipped_rows' => $import->skipped_rows,
            'percent' => $percent,
            'error_message' => $import->error_message,
        ]);
    }
}
