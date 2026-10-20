<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockReceivingBulkRequest;
use App\Http\Requests\StockReceivingRequest;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\StockReceiving;
use App\Models\Supplier;
use App\Services\StockReceivingService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockReceivingController extends Controller
{
    public function __construct(
        private readonly StockReceivingService $stockReceivingService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = StockReceiving::query()->with(['user', 'supplier_relationship']);

        // Filter status
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        // Filter supplier_uid
        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        // Filter purchase_order_uid
        if ($request->filled('purchase_order_uid')) {
            $query->where('purchase_order_uid', $request->input('purchase_order_uid'));
        }

        // Filter status_pembayaran
        if ($request->filled('status_pembayaran')) {
            $query->where('status_pembayaran', $request->string('status_pembayaran'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_penerimaan', 'ilike', "%{$keyword}%")
                    ->orWhere('supplier', 'ilike', "%{$keyword}%")
                    ->orWhere('nomor_faktur', 'ilike', "%{$keyword}%")
                    ->orWhereHas('supplier_relationship', function ($supQuery) use ($keyword) {
                        $supQuery->where('nama', 'ilike', "%{$keyword}%");
                    });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_penerimaan', 'supplier', 'nomor_faktur'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $receivings = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($receivings);
    }

    public function void(Request $request, string $stock_receiving_uid): JsonResponse
    {
        return $this->stockReceivingService->void($stock_receiving_uid, $request);
    }

    public function debtIndex(Request $request): JsonResponse
    {
        $query = StockReceiving::query()
            ->with(['user', 'supplier_relationship'])
            ->whereIn('status_pembayaran', ['pending', 'unpaid', 'partial']);

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        if ($request->filled('tanggal_dari')) {
            $query->whereDate('tanggal_terima', '>=', $request->input('from'));
        }

        if ($request->filled('tanggal_sampai')) {
            $query->whereDate('tanggal_terima', '<=', $request->input('to'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_penerimaan', 'ilike', "%{$keyword}%")
                    ->orWhere('supplier', 'ilike', "%{$keyword}%")
                    ->orWhere('nomor_faktur', 'ilike', "%{$keyword}%")
                    ->orWhereHas('supplier_relationship', function ($supQuery) use ($keyword) {
                        $supQuery->where('nama', 'ilike', "%{$keyword}%");
                    });
            });
        }

        $sortBy = $request->input('sort_by', 'tanggal_terima');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSortColumns = ['created_at', 'tanggal_terima', 'nomor_penerimaan', 'supplier', 'nomor_faktur', 'nilai_faktur'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('tanggal_terima', 'asc');
        }

        $receivings = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($receivings);
    }

    public function debtSummary(Request $request): JsonResponse
    {
        $tanggalDari = $request->input('from') ?? $request->input('tanggal_dari');
        $tanggalSampai = $request->input('to') ?? $request->input('tanggal_sampai');

        $query = Supplier::query()
            ->whereHas('stockReceivings', function ($q) use ($tanggalDari, $tanggalSampai) {
                $q->whereIn('status_pembayaran', ['pending', 'unpaid', 'partial']);
                if ($tanggalDari) {
                    $q->whereDate('tanggal_terima', '>=', $tanggalDari);
                }
                if ($tanggalSampai) {
                    $q->whereDate('tanggal_terima', '<=', $tanggalSampai);
                }
            });

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $likeOperator = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($q) use ($keyword, $likeOperator) {
                $q->where('nama', $likeOperator, "%{$keyword}%")
                    ->orWhere('nomor_telepon', $likeOperator, "%{$keyword}%");
            });
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['nama', 'created_at'];

        if (in_array($sortBy, $allowedSort)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        $paginated = $query->paginate($request->integer('per_page', 15));

        $transformedItems = collect($paginated->items())->map(function ($supplier) use ($tanggalDari, $tanggalSampai) {
            $receivingsQuery = $supplier->stockReceivings()
                ->whereIn('status_pembayaran', ['pending', 'unpaid', 'partial'])
                ->with(['payments', 'purchaseReturns']);

            if ($tanggalDari) {
                $receivingsQuery->whereDate('tanggal_terima', '>=', $tanggalDari);
            }
            if ($tanggalSampai) {
                $receivingsQuery->whereDate('tanggal_terima', '<=', $tanggalSampai);
            }

            $receivings = $receivingsQuery->get();

            $totalNilaiFaktur = 0;
            $totalHutang = 0;
            $totalDibayar = 0;

            foreach ($receivings as $receiving) {
                $totalNilaiFaktur += $receiving->nilai_faktur ?? 0;
                $totalHutang += $receiving->sisa_hutang;
                $totalPaid = $receiving->payments->where('status', '!=', 'void')->sum('jumlah_bayar');
                $totalDibayar += $totalPaid;
            }

            return [
                'supplier_uid' => $supplier->uid,
                'nama_supplier' => $supplier->nama,
                'email' => $supplier->email,
                'nomor_telepon' => $supplier->nomor_telepon,
                'alamat' => $supplier->alamat,
                'total_nilai_faktur' => $totalNilaiFaktur,
                'total_dibayar' => $totalDibayar,
                'total_hutang' => $totalHutang,
            ];
        });

        $paginated->setCollection($transformedItems);

        return $this->responsePaginated($paginated);
    }

    public function bulkStore(StockReceivingBulkRequest $request): JsonResponse
    {
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_DIRECT_PURCHASE, false),
            403,
            'Penerimaan pembelian langsung dari supplier di toko cabang tidak diizinkan.'
        );

        return $this->stockReceivingService->bulkStore($request);
    }

    public function store(StockReceivingRequest $request): JsonResponse
    {
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_DIRECT_PURCHASE, false),
            403,
            'Penerimaan pembelian langsung dari supplier di toko cabang tidak diizinkan.'
        );

        return $this->stockReceivingService->store($request);
    }

    public function show(string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        $receiving = $this->stockReceivingService->loadPoQuantityDetailsPublic($receiving);

        return $this->responseSuccess($receiving, 'Detail penerimaan barang.');
    }

    public function update(StockReceivingRequest $request, string $stock_receiving_uid): JsonResponse
    {
        return $this->stockReceivingService->update($request, $stock_receiving_uid);
    }

    public function updateItems(Request $request, string $stock_receiving_uid): JsonResponse
    {
        return $this->stockReceivingService->updateItems($request, $stock_receiving_uid);
    }

    public function destroy(string $stock_receiving_uid): JsonResponse
    {
        return $this->stockReceivingService->destroy($stock_receiving_uid);
    }

    public function updatePaymentStatus(Request $request, string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::find($stock_receiving_uid);

        if (! $receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        $validated = $request->validate([
            'status_pembayaran' => 'required|string|in:pending,paid',
        ]);

        $oldStatus = $receiving->status_pembayaran;
        $receiving->update([
            'status_pembayaran' => $validated['status_pembayaran'],
        ]);

        ActivityLog::log(
            'update_receiving_payment',
            "Invoice '{$receiving->nomor_faktur}' payment status updated from '{$oldStatus}' to '{$receiving->status_pembayaran}'.",
            $receiving,
            ['old' => ['status_pembayaran' => $oldStatus], 'new' => ['status_pembayaran' => $receiving->status_pembayaran]]
        );

        return $this->responseSuccess($receiving, 'Status pembayaran faktur berhasil diperbarui.');
    }

    public function comparePrices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.kuantitas' => ['nullable', 'numeric', 'min:0'],
        ]);

        $results = [];

        $productUids = array_column($validated['items'], 'product_uid');
        $products = Product::whereIn('uid', $productUids)->get()->keyBy('uid');

        foreach ($validated['items'] as $itemData) {
            $product = $products->get($itemData['product_uid']);
            if (! $product) {
                continue;
            }

            $rec = $product->stockPriceRecord(StoreContext::uid());
            $hargaBeliLama = (int) $rec->harga_beli;
            $hargaBeliBaru = (int) $itemData['harga_beli'];
            $hargaJualLama = (int) $rec->harga_jual;
            $marginLama = (float) $rec->margin;

            // Weighted average: (stok_lama × harga_beli_lama + qty_masuk × harga_beli_baru) / total.
            // Fallback ke simple average bila qty tidak dikirim atau nol (perilaku lama).
            $stokLama = (float) $rec->stok;
            $qtyMasuk = (float) ($itemData['kuantitas'] ?? 0);
            if ($qtyMasuk > 0 && ($stokLama + $qtyMasuk) > 0) {
                $hargaBeliAvg = (int) round((($stokLama * $hargaBeliLama) + ($qtyMasuk * $hargaBeliBaru)) / ($stokLama + $qtyMasuk));
            } else {
                $hargaBeliAvg = (int) round(($hargaBeliLama + $hargaBeliBaru) / 2);
            }

            if ($marginLama > 0) {
                $hargaJualSaran = (int) round($hargaBeliBaru * (1 + $marginLama / 100));
                $hargaJualSaranAvg = (int) round($hargaBeliAvg * (1 + $marginLama / 100));
            } else {
                $hargaJualSaran = $hargaJualLama;
                $hargaJualSaranAvg = $hargaJualLama;
            }

            $selisihHargaBeli = $hargaBeliBaru - $hargaBeliLama;
            $perluAlert = $hargaBeliBaru !== $hargaBeliLama;

            $results[] = [
                'product_uid' => $product->uid,
                'nama' => $product->nama,
                'harga_beli_lama' => $hargaBeliLama,
                'harga_beli_baru' => $hargaBeliBaru,
                'harga_jual_lama' => $hargaJualLama,
                'margin_lama' => $marginLama,
                'harga_jual_saran' => $hargaJualSaran,
                'selisih_harga_beli' => $selisihHargaBeli,
                'perlu_alert' => $perluAlert,
                'harga_beli_avg' => $hargaBeliAvg,
                'harga_jual_saran_avg' => $hargaJualSaranAvg,
            ];
        }

        return response()->json([
            'data' => $results,
        ]);
    }

    public function complete(string $stock_receiving_uid, Request $request): JsonResponse
    {
        return $this->stockReceivingService->complete($stock_receiving_uid, $request);
    }

    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string',
            'purchase_order_uid' => 'nullable|string|exists:purchase_orders,uid',
        ]);

        $product = Product::where('barcode', $validated['barcode'])
            ->where('status', '!=', 'archived')
            ->first();
        if (! $product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $poItemInfo = null;
        if (! empty($validated['purchase_order_uid'])) {
            $poItem = PurchaseOrderItem::where('purchase_order_uid', $validated['purchase_order_uid'])
                ->where('product_uid', $product->uid)
                ->first();

            if ($poItem) {
                $poItemInfo = [
                    'kuantitas_dipesan' => $poItem->kuantitas,
                    'kuantitas_sudah_diterima' => $poItem->kuantitas_diterima,
                    'sisa' => max(0, $poItem->kuantitas - $poItem->kuantitas_diterima),
                    'harga_estimasi' => $poItem->harga_estimasi,
                ];
            }
        }

        return response()->json([
            'product' => [
                'uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'is_raw_material' => (bool) $product->is_raw_material,
                'is_jasa' => (bool) $product->is_jasa,
                'harga_beli_terakhir' => $product->stockPriceRecord(StoreContext::uid())->harga_beli,
                'harga_jual' => $product->stockPriceRecord(StoreContext::uid())->harga_jual,
            ],
            'po_item' => $poItemInfo,
        ]);
    }
}
