<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\RequestTransfer;
use App\Models\StockTransfer;
use App\Models\Store;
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
     * supplier_sales_uid opsional (request bebas tanpa katalog).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_uid' => 'required|string|exists:suppliers,uid',
            'supplier_sales_uid' => 'nullable|string|exists:supplier_sales,uid',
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

        $transfer = DB::transaction(function () use ($validated, $items, $request) {
            $nomor = $this->generateNomorRequest();

            $transfer = RequestTransfer::create([
                'nomor_request' => $nomor,
                'supplier_uid' => $validated['supplier_uid'],
                'supplier_sales_uid' => $validated['supplier_sales_uid'] ?? null,
                'user_uid' => $request->user()->uid,
                'status' => 'pending',
                'catatan' => $validated['catatan'] ?? null,
                'tanggal_request' => $validated['tanggal_request'] ?? now()->toDateString(),
            ]);

            foreach ($items as $item) {
                $transfer->items()->create([
                    'product_uid' => $item['product_uid'],
                    'store_uid' => StoreContext::uid(),
                    'kuantitas' => $item['kuantitas'],
                ]);
            }

            return $transfer->load(['supplier', 'supplierSale', 'user', 'items.product']);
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
     * Summary per (supplier_uid, supplier_sales_uid) yang masih punya request pending.
     * Cabang (non-central) hanya melihat summary yang berisi item milik store-nya.
     */
    public function index(Request $request): JsonResponse
    {
        $query = RequestTransfer::query()->with(['supplier', 'supplierSale'])
            ->where('status', 'pending');

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->string('supplier_uid'));
        }

        // Cabang hanya melihat request yang menyangkut store-nya sendiri.
        $isCentral = StoreContext::enabled() && app(StoreContext::class)->store()->is_central;
        if (! $isCentral && StoreContext::enabled()) {
            $query->whereHas('items', fn ($q) => $q->where('store_uid', StoreContext::uid()));
        }

        $transfers = $query->get();

        $summaries = $transfers
            ->groupBy(fn ($t) => $t->supplier_uid.'|'.($t->supplier_sales_uid ?? 'null'))
            ->map(function ($group) {
                $first = $group->first();

                return [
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

        return $this->paginateSummaries($summaries, $request);
    }

    /**
     * Detail satu summary: request + item gabungan + stok pusat + kecukupan.
     */
    public function show(string $supplierUid, ?string $supplierSalesUid, Request $request): JsonResponse
    {
        $query = RequestTransfer::with(['supplier', 'supplierSale', 'user', 'items.product', 'items.store'])
            ->where('supplier_uid', $supplierUid)
            ->where('status', 'pending');

        if ($supplierSalesUid === 'null' || $supplierSalesUid === '') {
            $query->whereNull('supplier_sales_uid');
        } else {
            $query->where('supplier_sales_uid', $supplierSalesUid);
        }

        $isCentral = StoreContext::enabled() && app(StoreContext::class)->store()->is_central;
        if (! $isCentral && StoreContext::enabled()) {
            $query->whereHas('items', fn ($q) => $q->where('store_uid', StoreContext::uid()));
        }

        $transfers = $query->get();

        if ($transfers->isEmpty()) {
            return response()->json(['message' => 'Summary tidak ditemukan.'], 404);
        }

        $pusat = Store::where('is_central', true)->first();
        $stokPusat = [];
        if ($pusat) {
            $productUids = $transfers->flatMap(fn ($t) => $t->items->pluck('product_uid'))->unique();
            foreach ($productUids as $uid) {
                $product = Product::find($uid);
                if ($product) {
                    $stokPusat[$uid] = (float) ($product->storeRecord($pusat->uid)?->stok ?? 0);
                }
            }
        }

        $itemsGabungan = $transfers->flatMap(fn ($t) => $t->items)
            ->groupBy('product_uid')
            ->map(function ($group) use ($stokPusat) {
                $first = $group->first();

                return [
                    'product_uid' => $first->product_uid,
                    'nama' => $first->product?->nama,
                    'kuantitas' => (float) $group->sum(fn ($i) => (float) $i->kuantitas),
                    'qty_dipesan' => (float) $group->sum(fn ($i) => (float) $i->qty_dipesan),
                    'qty_dikirim' => (float) $group->sum(fn ($i) => (float) $i->qty_dikirim),
                    'stok_pusat' => $stokPusat[$first->product_uid] ?? 0,
                    'cukup' => ($stokPusat[$first->product_uid] ?? 0) >= (float) $group->sum(fn ($i) => (float) $i->kuantitas),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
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
                    'store_uid' => $t->items->first()?->store_uid,
                    'store_nama' => $t->items->first()?->store?->nama,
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
    public function reject(string $supplierUid, ?string $supplierSalesUid, Request $request): JsonResponse
    {
        $transfers = $this->pendingInSummary($supplierUid, $supplierSalesUid);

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
            count($transfers)." request transfer untuk supplier {$supplierUid} ditolak.",
            $transfers->first(),
            ['new' => ['status' => 'rejected']]
        );

        return response()->json([
            'message' => 'Semua request pada summary berhasil ditolak.',
            'status' => 'success',
        ]);
    }

    /**
     * Order: buat 1 PO qty gabungan (item kurang = belum dipesan) → semua ordered.
     * PO store_uid = pusat eksplisit (bukan StoreContext).
     */
    public function order(string $supplierUid, ?string $supplierSalesUid, Request $request): JsonResponse
    {
        $transfers = $this->pendingInSummary($supplierUid, $supplierSalesUid);

        if ($transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'summary' => ['Tidak ada request pending pada summary ini.'],
            ]);
        }

        $pusat = $this->centralStore();

        $po = DB::transaction(function () use ($transfers, $supplierUid, $pusat) {
            $nomor = $this->generateNomorPo();

            $itemsGabungan = $transfers->flatMap(fn ($t) => $t->items)
                ->groupBy('product_uid')
                ->map(function ($group) {
                    $first = $group->first();
                    $hargaEstimasi = $this->hargaEstimasiProduk($first->product_uid, $first->requestTransfer?->supplier_sales_uid);

                    return [
                        'product_uid' => $first->product_uid,
                        'kuantitas' => (float) $group->sum(fn ($i) => (float) $i->kuantitas - (float) $i->qty_dipesan),
                        'harga_estimasi' => $hargaEstimasi,
                    ];
                })
                ->filter(fn ($item) => $item['kuantitas'] > 0)
                ->values();

            if ($itemsGabungan->isEmpty()) {
                throw ValidationException::withMessages([
                    'summary' => ['Semua item sudah dipesan (tidak ada item kurang).'],
                ]);
            }

            $nilaiEstimasi = (int) $itemsGabungan->sum(fn ($i) => $i['kuantitas'] * $i['harga_estimasi']);

            $po = PurchaseOrder::create([
                'store_uid' => $pusat->uid,
                'nomor_po' => $nomor,
                'supplier_uid' => $supplierUid,
                'supplier_name' => $transfers->first()->supplier?->nama,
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

            // Tandai semua request + item → ordered / qty_dipesan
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
     * Kirim: per cabang asal, 1 StockTransfer DRAFT (source = pusat eksplisit,
     * dest = cabang). Stok pusat belum keluar sampai transfer di-finalize di
     * modul stock-transfer.
     */
    public function send(string $supplierUid, ?string $supplierSalesUid, Request $request): JsonResponse
    {
        $transfers = $this->pendingInSummary($supplierUid, $supplierSalesUid);

        if ($transfers->isEmpty()) {
            throw ValidationException::withMessages([
                'summary' => ['Tidak ada request pending pada summary ini.'],
            ]);
        }

        $pusat = $this->centralStore();

        // Validasi stok pusat cukup (all-or-nothing sebelum buat transfer).
        $stokPusat = $this->stokPusatMap($transfers, $pusat);
        foreach ($stokPusat as $productUid => $stok) {
            $diminta = (float) $transfers->flatMap(fn ($t) => $t->items)
                ->where('product_uid', $productUid)
                ->sum(fn ($i) => (float) $i->kuantitas - (float) $i->qty_dikirim);
            if ($diminta > $stok) {
                $product = Product::find($productUid);
                throw ValidationException::withMessages([
                    'items' => ["Stok pusat tidak cukup untuk {$product?->nama}. Tersedia: {$stok}, diminta: {$diminta}."],
                ]);
            }
        }

        // Per cabang asal → 1 StockTransfer draft (source = pusat).
        $created = DB::transaction(function () use ($transfers, $pusat, $request) {
            $perStore = $transfers->flatMap(fn ($t) => $t->items)
                ->groupBy('store_uid');

            $createdTransfers = [];

            foreach ($perStore as $storeUid => $items) {
                if (empty($storeUid)) {
                    continue;
                }

                $draft = $this->createDraftTransfer($pusat, $storeUid, $items, $request);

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

    private function pendingInSummary(string $supplierUid, ?string $supplierSalesUid): Collection
    {
        $query = RequestTransfer::with('items')->where('supplier_uid', $supplierUid)->where('status', 'pending');

        if ($supplierSalesUid === 'null' || $supplierSalesUid === '') {
            $query->whereNull('supplier_sales_uid');
        } else {
            $query->where('supplier_sales_uid', $supplierSalesUid);
        }

        return $query->get();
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

    private function stokPusatMap($transfers, Store $pusat): array
    {
        $productUids = $transfers->flatMap(fn ($t) => $t->items->pluck('product_uid'))->unique();
        $map = [];

        foreach ($productUids as $uid) {
            $product = Product::find($uid);
            if ($product) {
                $map[$uid] = (float) ($product->storeRecord($pusat->uid)?->stok ?? 0);
            }
        }

        return $map;
    }

    /** Buat StockTransfer draft via service yang sudah ada (source = StoreContext = pusat). */
    private function createDraftTransfer(Store $pusat, string $storeUid, $items, Request $request): StockTransfer
    {
        $previousContext = null;
        $wasBound = app()->bound(StoreContext::class);
        if ($wasBound) {
            $previousContext = app(StoreContext::class);
        }

        $enabledBefore = config('multistore.enabled');
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($pusat));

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
