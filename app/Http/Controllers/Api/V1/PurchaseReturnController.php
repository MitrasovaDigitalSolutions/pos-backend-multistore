<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseReturnRequest;
use App\Models\PurchaseReturn;
use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\PurchaseReturnItem;
use App\Models\StockReceivingItem;
use App\Models\ActivityLog;
use App\Http\Requests\PurchaseReturnBulkRequest;
use App\Services\PurchaseReturnService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseReturnController extends Controller
{
    public function __construct(
        protected PurchaseReturnService $purchaseReturnService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = PurchaseReturn::query()->with(['user', 'supplier', 'stockReceiving']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        if ($request->filled('stock_receiving_uid')) {
            $query->where('stock_receiving_uid', $request->input('stock_receiving_uid'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_retur', '>=', $request->string('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_retur', '<=', $request->string('end_date'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_retur', 'ilike', "%{$keyword}%")
                  ->orWhereHas('supplier', function ($supQuery) use ($keyword) {
                      $supQuery->where('nama', 'ilike', "%{$keyword}%");
                  });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_retur', 'tanggal_retur', 'total_nominal'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $returns = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($returns);
    }

    public function store(PurchaseReturnRequest $request): JsonResponse
    {
        return $this->purchaseReturnService->createReturn($request->validated(), $request);
    }

    public function bulkStore(PurchaseReturnBulkRequest $request): JsonResponse
    {
        return $this->purchaseReturnService->bulkCreateReturns($request->validated(), $request);
    }

    public function show(string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::with(['items.product', 'user', 'supplier', 'stockReceiving'])->find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($return, 'Detail retur pembelian.');
    }

    public function update(PurchaseReturnRequest $request, string $purchase_return_uid): JsonResponse
    {
        $return = PurchaseReturn::find($purchase_return_uid);

        if (!$return) {
            return response()->json(['message' => 'Data retur pembelian tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($return);

        if ($return->status !== 'draft') {
            return response()->json(['message' => 'Hanya retur pembelian dengan status draft yang dapat diubah.'], 422);
        }

        $validated = $request->validated();
        $stockReceivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'] ?? $return->stock_receiving_uid;

        if ($stockReceivingId) {
            $receiving = StockReceiving::find($stockReceivingId);
            if (!$receiving) {
                return response()->json(['message' => 'Penerimaan barang tidak ditemukan.'], 404);
            }
            if ($receiving->status !== 'completed') {
                return response()->json(['message' => 'Tidak dapat melakukan retur pada penerimaan barang yang belum selesai.'], 422);
            }
        }

        $updatedReturn = DB::transaction(function () use ($validated, $return, $stockReceivingId) {
            $return->update([
                'stock_receiving_uid' => $stockReceivingId,
                'supplier_uid' => $validated['supplier_uid'] ?? $return->supplier_uid,
                'tanggal_retur' => $validated['tanggal_retur'] ?? $return->tanggal_retur,
                'catatan' => $validated['catatan'] ?? $return->catatan,
            ]);

            return $return->load(['items.product', 'user', 'supplier', 'stockReceiving']);
        });

        ActivityLog::log(
            'update_purchase_return_draft',
            "Draft Purchase Return '{$return->nomor_retur}' was updated.",
            $updatedReturn,
            ['new' => $updatedReturn->toArray()]
        );

        return $this->responseSuccess($updatedReturn, 'Retur pembelian berhasil diperbarui.');
    }

    public function destroy(string $purchase_return_uid): JsonResponse
    {
        return $this->purchaseReturnService->deleteReturn($purchase_return_uid);
    }

    public function finalize(Request $request, string $purchase_return_uid): JsonResponse
    {
        return $this->purchaseReturnService->finalizeReturn($request, $purchase_return_uid);
    }

    public function returnableItems(string $stock_receiving_uid): JsonResponse
    {
        $receiving = StockReceiving::with(['items.product'])->find($stock_receiving_uid);
        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        // Sum returned quantities for this stock_receiving
        $returnedQuantities = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($stock_receiving_uid) {
            $query->where('stock_receiving_uid', $stock_receiving_uid)
                  ->where('status', 'completed');
        })
        ->groupBy('product_uid')
        ->select('product_uid', DB::raw('SUM(kuantitas) as total_returned'))
        ->pluck('total_returned', 'product_uid')
        ->toArray();

        $returnableItems = [];
        foreach ($receiving->items as $item) {
            $returned = $returnedQuantities[$item->product_uid] ?? 0;
            $sisa = max(0, $item->kuantitas - $returned);

            $returnableItems[] = [
                'product_uid' => $item->product_uid,
                'product' => $item->product,
                'kuantitas_diterima' => $item->kuantitas,
                'kuantitas_diretur' => $returned,
                'kuantitas_sisa' => $sisa,
                'harga_beli' => $item->harga_beli,
            ];
        }

        return $this->responseSuccess($returnableItems, 'Returnable items for receiving.');
    }

    public function scan(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => 'required|string',
            'stock_receiving_uid' => 'required_without:receiving_uid|string|exists:stock_receivings,uid',
            'receiving_uid' => 'required_without:stock_receiving_uid|string|exists:stock_receivings,uid',
        ]);

        $product = Product::where('barcode', $validated['barcode'])
            ->where('status', '!=', 'archived')
            ->first();
        if (!$product) {
            return response()->json(['message' => 'Produk tidak ditemukan.'], 404);
        }

        $receivingId = $validated['receiving_uid'] ?? $validated['stock_receiving_uid'];
        
        $receivingItem = StockReceivingItem::where('stock_receiving_uid', $receivingId)
            ->where('product_uid', $product->uid)
            ->first();

        if (!$receivingItem) {
            return response()->json([
                'message' => 'Produk tidak terdaftar dalam penerimaan barang ini.'
            ], 422);
        }

        // Calculate returnable quantity
        $returnedQty = PurchaseReturnItem::whereHas('purchaseReturn', function ($query) use ($receivingId) {
            $query->where('stock_receiving_uid', $receivingId)
                  ->where('status', 'completed');
        })
        ->where('product_uid', $product->uid)
        ->sum('kuantitas');

        $sisa = max(0, $receivingItem->kuantitas - $returnedQty);

        return response()->json([
            'product' => [
                'uid' => $product->uid,
                'nama' => $product->nama,
                'barcode' => $product->barcode,
                'harga_beli' => $receivingItem->harga_beli,
            ],
            'kuantitas_diterima' => $receivingItem->kuantitas,
            'kuantitas_diretur' => $returnedQty,
            'kuantitas_sisa' => $sisa,
        ]);
    }

    public function updateItems(Request $request, string $purchase_return_uid): JsonResponse
    {
        return $this->purchaseReturnService->updateReturnItems($request, $purchase_return_uid);
    }
}
