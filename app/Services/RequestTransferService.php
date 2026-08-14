<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\RequestTransfer;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierSaleItem;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RequestTransferService
{
    /**
     * Buat request transfer (1 submit = 1 request). Item kuantitas 0 diabaikan.
     * request_to = toko sumber (default: pusat); supplier_sales_uid opsional.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_uid' => 'nullable|string|exists:suppliers,uid',
            'supplier_sales_uid' => 'nullable|string|exists:supplier_sales,uid',
            'request_to' => 'nullable|string|exists:stores,uid',
            'catatan' => 'nullable|string',
            'tanggal_request' => 'nullable|date',
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0'],
        ]);

        $items = collect($validated['items'])
            ->filter(fn ($item) => (float) $item['kuantitas'] > 0)
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['Minimal harus ada 1 item dengan kuantitas lebih dari 0.'],
            ]);
        }

        $requestBy = StoreContext::uid();
        $requestTo = $validated['request_to'] ?? $this->centralStore()->uid;

        if ($requestTo === $requestBy) {
            throw ValidationException::withMessages([
                'request_to' => ['Toko sumber (request_to) tidak boleh sama dengan toko peminta.'],
            ]);
        }

        $transfer = DB::transaction(function () use ($validated, $items, $request, $requestBy, $requestTo) {
            $nomor = $this->generateNomorRequest();

            $transfer = RequestTransfer::create([
                'nomor_request' => $nomor,
                'supplier_uid' => $validated['supplier_uid'] ?? null,
                'supplier_sales_uid' => $validated['supplier_sales_uid'] ?? null,
                'request_by' => $requestBy,
                'request_to' => $requestTo,
                'user_uid' => $request->user()->uid,
                'status' => 'pending',
                'catatan' => $validated['catatan'] ?? null,
                'tanggal_request' => $validated['tanggal_request'] ?? now()->toDateString(),
            ]);

            foreach ($items as $item) {
                $transfer->items()->create([
                    'product_uid' => $item['product_uid'],
                    'store_uid' => $requestBy,
                    'kuantitas' => $item['kuantitas'],
                ]);
            }

            return $transfer->load(['supplier', 'supplierSale', 'user', 'requestedBy', 'requestedTo', 'items.product']);
        });

        ActivityLog::log(
            'create_request_transfer',
            "Request transfer {$transfer->nomor_request} dibuat.",
            $transfer,
            ['new' => $transfer->toArray()]
        );

        return response()->json([
            'data' => $transfer,
            'message' => 'Request transfer berhasil dikirim.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Summary pending di mana store aktif = request_to (permintaan masuk).
     */
    public function incoming(Request $request): JsonResponse
    {
        $query = RequestTransfer::query()->with(['supplier', 'supplierSale', 'requestedBy', 'requestedTo'])
            ->where('status', 'pending')
            ->where('request_to', StoreContext::uid());

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->string('supplier_uid'));
        }

        return $this->paginateSummaries($this->buildSummaries($query->get()), $request);
    }

    /**
     * Summary pending di mana store aktif = request_by (permintaan keluar).
     */
    public function outgoing(Request $request): JsonResponse
    {
        $query = RequestTransfer::query()->with(['supplier', 'supplierSale', 'requestedBy', 'requestedTo'])
            ->where('status', 'pending')
            ->where('request_by', StoreContext::uid());

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->string('supplier_uid'));
        }

        return $this->paginateSummaries($this->buildSummaries($query->get()), $request);
    }

    /**
     * Detail satu summary: request + item gabungan + stok toko sumber + kecukupan.
     */
    public function show(string $summaryUid, Request $request): JsonResponse
    {
        $key = $this->parseSummaryUid($summaryUid);
        $requestTo = $key['request_to'];

        $this->authorizeInvolved($requestTo);

        $query = RequestTransfer::with(['supplier', 'supplierSale', 'user', 'requestedBy', 'requestedTo', 'items.product.productStores', 'items.store'])
            ->where('request_to', $requestTo)
            ->where('status', 'pending');

        if ($key['supplier_uid'] === null) {
            $query->whereNull('supplier_uid');
        } else {
            $query->where('supplier_uid', $key['supplier_uid']);
        }

        if ($key['supplier_sales_uid'] === null) {
            $query->whereNull('supplier_sales_uid');
        } else {
            $query->where('supplier_sales_uid', $key['supplier_sales_uid']);
        }

        $transfers = $query->get();

        if ($transfers->isEmpty()) {
            return response()->json(['message' => 'Summary tidak ditemukan.'], 404);
        }

        $source = $this->storeOrFail($requestTo);
        $stokSource = $this->stokMap($transfers, $source);

        $itemsGabungan = $transfers->flatMap(fn ($t) => $t->items)
            ->groupBy('product_uid')
            ->map(function ($group) use ($stokSource) {
                $first = $group->first();
                $product = $first->product;
                // Harga = pivot product_stores milik store yang melihat (StoreContext),
                // fallback ke kolom global product bila pivot belum ada.
                $pivot = $product?->storeRecord(StoreContext::uid());

                return [
                    'product_uid' => $first->product_uid,
                    'nama' => $product?->nama,
                    'barcode' => $product?->barcode,
                    'harga_beli' => (int) ($pivot?->harga_beli ?? $product?->harga_beli ?? 0),
                    'harga_jual' => (int) ($pivot?->harga_jual ?? $product?->harga_jual ?? 0),
                    'kuantitas' => (float) $group->sum(fn ($i) => (float) $i->kuantitas),
                    'qty_dipesan' => (float) $group->sum(fn ($i) => (float) $i->qty_dipesan),
                    'qty_dikirim' => (float) $group->sum(fn ($i) => (float) $i->qty_dikirim),
                    'stok_source' => $stokSource[$first->product_uid] ?? 0,
                    'cukup' => ($stokSource[$first->product_uid] ?? 0) >= (float) $group->sum(fn ($i) => (float) $i->kuantitas),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'request_to' => $requestTo,
                'request_to_nama' => $source->nama,
                'supplier_uid' => $transfers->first()->supplier_uid,
                'supplier_nama' => $transfers->first()->supplier?->nama,
                'supplier_sales_uid' => $transfers->first()->supplier_sales_uid,
                'supplier_sales_nama' => $transfers->first()->supplier_sales_uid
                    ? ($transfers->first()->supplierSale?->nama ?? null)
                    : null,
                'requests' => $transfers->map(fn ($t) => [
                    'uid' => $t->uid,
                    'nomor_request' => $t->nomor_request,
                    'status' => $t->status,
                    'catatan' => $t->catatan,
                    'tanggal_request' => $t->tanggal_request?->toDateString(),
                    'user' => $t->user?->name,
                    'store_uid' => $t->request_by,
                    'store_nama' => $t->requestedBy?->nama,
                    'items' => $t->items->map(fn ($i) => [
                        'product_uid' => $i->product_uid,
                        'nama' => $i->product?->nama,
                        'kuantitas' => (float) $i->kuantitas,
                        'qty_dipesan' => (float) $i->qty_dipesan,
                        'qty_dikirim' => (float) $i->qty_dikirim,
                    ]),
                ]),
                'items' => $itemsGabungan,
            ],
            'message' => 'Detail summary request transfer.',
            'status' => 'success',
        ]);
    }

    /** Reject semua request pending dalam summary. */
    public function reject(string $summaryUid, Request $request): JsonResponse
    {
        $key = $this->parseSummaryUid($summaryUid);
        $this->authorizeSource($key['request_to']);

        $transfers = $this->pendingInSummary($key['request_to'], $key['supplier_uid'], $key['supplier_sales_uid']);

        if ($transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'summary' => ['Tidak ada request pending pada summary ini.'],
            ]);
        }

        DB::transaction(function () use ($transfers) {
            foreach ($transfers as $transfer) {
                $transfer->update(['status' => 'rejected']);
            }
        });

        ActivityLog::log(
            'reject_request_transfer',
            count($transfers)." request transfer untuk supplier {$key['supplier_uid']} ditolak.",
            $transfers->first(),
            ['new' => ['status' => 'rejected']]
        );

        return response()->json([
            'message' => 'Semua request pada summary berhasil ditolak.',
            'status' => 'success',
        ]);
    }

    /**
     * Order: buat 1 PO qty gabungan hanya item yang stok toko sumber kurang
     * (qty = selisih permintaan dikurangi stok sumber; item cukup dilewati).
     * PO store_uid = toko sumber (request_to), bukan StoreContext.
     */
    public function order(string $summaryUid, Request $request): JsonResponse
    {
        $key = $this->parseSummaryUid($summaryUid);
        $this->authorizeSource($key['request_to']);

        // Supplier diisi saat order (wajib kalau request dibuat tanpa supplier).
        $validated = $request->validate([
            'supplier_uid' => 'nullable|string|exists:suppliers,uid',
        ]);
        $supplierUid = $validated['supplier_uid'] ?? $key['supplier_uid'];

        if (! $supplierUid) {
            throw ValidationException::withMessages([
                'supplier_uid' => ['Supplier wajib diisi saat order (request ini dibuat tanpa supplier).'],
            ]);
        }

        $transfers = $this->pendingInSummary($key['request_to'], $key['supplier_uid'], $key['supplier_sales_uid']);

        if ($transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'summary' => ['Tidak ada request pending pada summary ini.'],
            ]);
        }

        $source = $this->storeOrFail($key['request_to']);
        $stokSource = $this->stokMap($transfers, $source);

        $po = DB::transaction(function () use ($transfers, $key, $supplierUid, $stokSource) {
            $nomor = $this->generateNomorPo();

            $itemsGabungan = $transfers->flatMap(fn ($t) => $t->items)
                ->groupBy('product_uid')
                ->map(function ($group) use ($stokSource) {
                    $first = $group->first();
                    $diminta = (float) $group->sum(fn ($i) => (float) $i->kuantitas - (float) $i->qty_dipesan);

                    return [
                        'product_uid' => $first->product_uid,
                        'kuantitas' => max(0.0, $diminta - (float) ($stokSource[$first->product_uid] ?? 0)),
                        'harga_estimasi' => $this->hargaEstimasiProduk($first->product_uid, $first->requestTransfer?->supplier_sales_uid),
                    ];
                })
                ->filter(fn ($item) => $item['kuantitas'] > 0)
                ->values();

            if ($itemsGabungan->isEmpty()) {
                throw ValidationException::withMessages([
                    'summary' => ['Semua item sudah tersedia di stok toko sumber (tidak ada yang perlu dipesan).'],
                ]);
            }

            $nilaiEstimasi = (int) $itemsGabungan->sum(fn ($i) => $i['kuantitas'] * $i['harga_estimasi']);

            $supplier = Supplier::find($supplierUid);

            $po = PurchaseOrder::create([
                'store_uid' => $key['request_to'],
                'nomor_po' => $nomor,
                'supplier_uid' => $supplierUid,
                'supplier_name' => $supplier?->nama,
                'tanggal_po' => now()->toDateString(),
                'status' => 'ordered',
                'nilai_estimasi' => $nilaiEstimasi,
                'catatan' => 'Dibuat otomatis dari summary request transfer.',
                'user_uid' => Auth::id() ?? '',
            ]);

            foreach ($itemsGabungan as $item) {
                PurchaseOrderItem::create([
                    'purchase_order_uid' => $po->uid,
                    'product_uid' => $item['product_uid'],
                    'kuantitas' => $item['kuantitas'],
                    'harga_estimasi' => $item['harga_estimasi'],
                ]);
            }

            // Tandai semua request + item → ordered / qty_dipesan.
            foreach ($transfers as $transfer) {
                $transfer->update(['status' => 'ordered']);
                foreach ($transfer->items as $item) {
                    $item->update(['qty_dipesan' => $item->kuantitas]);
                }
            }

            return $po->load(['items.product', 'supplier']);
        });

        ActivityLog::log(
            'order_request_transfer',
            "PO {$po->nomor_po} dibuat dari summary request transfer.",
            $po,
            ['new' => $po->toArray()]
        );

        return response()->json([
            'data' => $po,
            'message' => 'Purchase Order berhasil dibuat dari summary.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Kirim: per cabang asal, 1 StockTransfer DRAFT (source = toko sumber
     * request_to, dest = cabang peminta). Stok belum keluar sampai transfer
     * di-finalize di modul stock-transfer.
     */
    public function send(string $summaryUid, Request $request): JsonResponse
    {
        $key = $this->parseSummaryUid($summaryUid);
        $this->authorizeSource($key['request_to']);

        $transfers = $this->pendingInSummary($key['request_to'], $key['supplier_uid'], $key['supplier_sales_uid']);

        if ($transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'summary' => ['Tidak ada request pending pada summary ini.'],
            ]);
        }

        $source = $this->storeOrFail($key['request_to']);

        // Validasi stok sumber cukup (all-or-nothing sebelum buat transfer).
        $stokSource = $this->stokMap($transfers, $source);
        foreach ($stokSource as $productUid => $stok) {
            $diminta = (float) $transfers->flatMap(fn ($t) => $t->items)
                ->where('product_uid', $productUid)
                ->sum(fn ($i) => (float) $i->kuantitas - (float) $i->qty_dikirim);
            if ($diminta > $stok) {
                $product = Product::find($productUid);
                throw ValidationException::withMessages([
                    'items' => ["Stok toko sumber tidak cukup untuk {$product?->nama}. Tersedia: {$stok}, diminta: {$diminta}."],
                ]);
            }
        }

        // Per cabang asal → 1 StockTransfer draft (source = request_to).
        $created = DB::transaction(function () use ($transfers, $source, $request) {
            $perStore = $transfers->flatMap(fn ($t) => $t->items)
                ->groupBy('store_uid');

            $createdTransfers = [];

            foreach ($perStore as $storeUid => $items) {
                if (empty($storeUid)) {
                    continue;
                }

                $draft = $this->createDraftTransfer($source, $storeUid, $items, $request);

                foreach ($items as $item) {
                    $item->update(['qty_dikirim' => $item->kuantitas]);
                }

                $createdTransfers[] = $draft;
            }

            foreach ($transfers as $transfer) {
                $transfer->update(['status' => 'transferred']);
            }

            return $createdTransfers;
        });

        ActivityLog::log(
            'send_request_transfer',
            count($created).' draft transfer stok dibuat dari summary request transfer.',
            $transfers->first(),
            ['new' => ['status' => 'transferred']]
        );

        return response()->json([
            'data' => $created,
            'message' => 'Transfer stok draft berhasil dibuat per cabang. Selesaikan finalize di modul stock transfer.',
            'status' => 'success',
        ], 201);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function buildSummaries(Collection $transfers): Collection
    {
        return $transfers
            ->groupBy(fn ($t) => ($t->supplier_uid ?? 'null').'|'.($t->supplier_sales_uid ?? 'null'))
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'summary_uid' => $this->summaryUid($first->request_to, $first->supplier_uid, $first->supplier_sales_uid),
                    'request_to' => $first->request_to,
                    'request_to_nama' => $first->requestedTo?->nama,
                    'supplier_uid' => $first->supplier_uid,
                    'supplier_nama' => $first->supplier?->nama,
                    'supplier_sales_uid' => $first->supplier_sales_uid,
                    'supplier_sales_nama' => $first->supplier_sales_uid
                        ? ($first->supplierSale?->nama ?? null)
                        : null,
                    'request_count' => $group->count(),
                    'total_item_lines' => $group->sum(fn ($t) => $t->items()->count()),
                    'tanggal_request_terakhir' => $group->max('tanggal_request'),
                ];
            })
            ->values();
    }

    /** Encode key summary (request_to|supplier|katalog) jadi uid URL-safe. */
    private function summaryUid(string $requestTo, ?string $supplierUid, ?string $supplierSalesUid): string
    {
        $key = $requestTo.'|'.($supplierUid ?? '').'|'.($supplierSalesUid ?? '');

        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }

    /** Decode summary_uid kembali ke komponen key. */
    private function parseSummaryUid(string $summaryUid): array
    {
        $key = base64_decode(strtr($summaryUid, '-_', '+/'), true);

        if ($key === false || substr_count($key, '|') !== 2) {
            abort(404, 'Summary tidak ditemukan.');
        }

        [$requestTo, $supplierUid, $supplierSalesUid] = explode('|', $key);

        if ($requestTo === '') {
            abort(404, 'Summary tidak ditemukan.');
        }

        return [
            'request_to' => $requestTo,
            'supplier_uid' => $supplierUid !== '' ? $supplierUid : null,
            'supplier_sales_uid' => $supplierSalesUid !== '' ? $supplierSalesUid : null,
        ];
    }

    private function pendingInSummary(string $requestTo, ?string $supplierUid, ?string $supplierSalesUid): Collection
    {
        $query = RequestTransfer::with('items')
            ->where('request_to', $requestTo)
            ->where('status', 'pending');

        if ($supplierUid === null) {
            $query->whereNull('supplier_uid');
        } else {
            $query->where('supplier_uid', $supplierUid);
        }

        if ($supplierSalesUid === null) {
            $query->whereNull('supplier_sales_uid');
        } else {
            $query->where('supplier_sales_uid', $supplierSalesUid);
        }

        return $query->get();
    }

    /** Hanya peminta (request_by) atau sumber (request_to) yang boleh lihat summary. */
    private function authorizeInvolved(string $requestTo): void
    {
        $uid = StoreContext::uid();
        $involved = RequestTransfer::where('request_to', $requestTo)
            ->where('status', 'pending')
            ->where(fn ($q) => $q->where('request_by', $uid)->orWhere('request_to', $uid))
            ->exists();

        if (! $involved) {
            abort(404, 'Summary tidak ditemukan.');
        }
    }

    /** Hanya toko sumber (request_to) yang boleh memproses (reject/order/send). */
    private function authorizeSource(string $requestTo): void
    {
        if (StoreContext::uid() !== $requestTo) {
            abort(403, 'Hanya toko sumber (request_to) yang dapat memproses summary ini.');
        }
    }

    private function centralStore(): Store
    {
        $pusat = Store::where('is_central', true)->first();

        if (! $pusat) {
            throw ValidationException::withMessages([
                'summary' => ['Toko pusat (is_central) belum dikonfigurasi.'],
            ]);
        }

        return $pusat;
    }

    private function storeOrFail(string $uid): Store
    {
        $store = Store::find($uid);

        if (! $store) {
            throw ValidationException::withMessages([
                'summary' => ['Toko sumber tidak ditemukan.'],
            ]);
        }

        return $store;
    }

    private function stokMap($transfers, Store $source): array
    {
        $productUids = $transfers->flatMap(fn ($t) => $t->items->pluck('product_uid'))->unique()->all();
        $map = [];

        if ($productUids) {
            $products = Product::with('productStores')->whereIn('uid', $productUids)->get();

            foreach ($products as $product) {
                $map[$product->uid] = (float) ($product->storeRecord($source->uid)?->stok ?? 0);
            }
        }

        return $map;
    }

    /** Buat StockTransfer draft via service yang sudah ada (source = StoreContext = toko sumber). */
    private function createDraftTransfer(Store $source, string $storeUid, $items, Request $request): StockTransfer
    {
        $previousContext = null;
        $wasBound = app()->bound(StoreContext::class);
        if ($wasBound) {
            $previousContext = app(StoreContext::class);
        }

        $enabledBefore = config('multistore.enabled');
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($source));

        try {
            $response = app(StockTransferService::class)->create([
                'store_uid_destination' => $storeUid,
                'catatan' => 'Dibuat otomatis dari request transfer.',
                'items' => $items->map(fn ($i) => [
                    'product_uid' => $i->product_uid,
                    'kuantitas' => (float) $i->kuantitas - (float) $i->qty_dikirim,
                ])->filter(fn ($i) => $i['kuantitas'] > 0)->values()->toArray(),
            ]);
        } finally {
            config(['multistore.enabled' => $enabledBefore]);
            if ($wasBound) {
                app()->instance(StoreContext::class, $previousContext);
            } else {
                app()->forgetInstance(StoreContext::class);
            }
        }

        return StockTransfer::where('nomor_transfer', data_get($response->getData(), 'data.nomor_transfer'))->firstOrFail();
    }

    private function hargaEstimasiProduk(string $productUid, ?string $supplierSalesUid): int
    {
        if ($supplierSalesUid) {
            $item = SupplierSaleItem::where('supplier_sales_uid', $supplierSalesUid)
                ->where('product_uid', $productUid)
                ->first();
            if ($item) {
                return (int) $item->harga_estimasi;
            }
        }

        $product = Product::find($productUid);

        return $product ? (int) $product->harga_beli : 0;
    }

    private function generateNomorRequest(): string
    {
        do {
            $number = 'REQ-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (RequestTransfer::where('nomor_request', $number)->exists());

        return $number;
    }

    private function generateNomorPo(): string
    {
        do {
            $number = 'PO-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (PurchaseOrder::withoutGlobalScopes()->where('nomor_po', $number)->exists());

        return $number;
    }

    private function paginateSummaries(Collection $summaries, Request $request): JsonResponse
    {
        $perPage = $request->integer('per_page', 15);
        $page = $request->integer('page', 1);
        $items = $summaries->forPage($page, $perPage)->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($summaries->count() / max(1, $perPage))),
                'per_page' => $perPage,
                'total' => $summaries->count(),
            ],
            'status' => 'success',
        ]);
    }
}
