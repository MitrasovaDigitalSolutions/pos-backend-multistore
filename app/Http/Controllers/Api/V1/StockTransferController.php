<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStockTransferRequest;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockTransferController extends Controller
{
    public function __construct(private StockTransferService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $storeUid = StoreContext::uid();
        $direction = $request->input('direction'); // outgoing | incoming

        $query = StockTransfer::with(['items.product', 'sourceStore', 'destinationStore']);

        if ($storeUid) {
            if ($direction === 'outgoing') {
                $query->where('store_uid_source', $storeUid);
            } elseif ($direction === 'incoming') {
                $query->where('store_uid_destination', $storeUid);
            } else {
                $query->where(fn ($q) => $q->where('store_uid_source', $storeUid)
                    ->orWhere('store_uid_destination', $storeUid));
            }
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->has('perlu_review') && $request->boolean('perlu_review')) {
            $query->where('perlu_review', true);
        }

        $transfers = $query->latest()->paginate($request->input('per_page', 15));

        return $this->responsePaginated($transfers);
    }

    public function show(StockTransfer $stock_transfer): JsonResponse
    {
        $stock_transfer->load(['items.product', 'sourceStore', 'destinationStore', 'sourceUser', 'destinationUser']);
        return $this->responseSuccess($stock_transfer);
    }

    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        return $this->service->create($request->validated());
    }

    public function finalize(StockTransfer $stock_transfer): JsonResponse
    {
        return $this->service->finalize($stock_transfer);
    }

    public function receive(Request $request, StockTransfer $stock_transfer): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.product_uid' => ['required_with:items', 'string', 'uuid'],
            'items.*.status' => ['nullable', 'in:received,rejected'],
            'items.*.jenis_selisih' => ['nullable', 'in:salah_input,rusak,hilang'],
            'items.*.kuantitas_diterima' => ['nullable', 'numeric', 'min:0'],
            'items.*.keterangan' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->service->receive($stock_transfer, $validated);
    }

    public function cancel(Request $request, StockTransfer $stock_transfer): JsonResponse
    {
        $request->validate(['alasan' => ['nullable', 'string', 'max:500']]);
        return $this->service->cancel($stock_transfer, $request->input('alasan'));
    }

    public function printSuratJalan(StockTransfer $stock_transfer)
    {
        $printService = app(\App\Services\Reports\PrintService::class);
        return $printService->printSuratJalan($stock_transfer);
    }

    public function reviewed(StockTransfer $stock_transfer): JsonResponse
    {
        $storeUid = StoreContext::uid();
        $store = \App\Models\Store::where('uid', $storeUid)->first();

        if (!$store || !$store->is_central) {
            abort(403, 'Hanya pusat yang dapat melakukan review.');
        }

        $stock_transfer->update([
            'perlu_review' => false,
            'direview_at' => now(),
        ]);

        \App\Models\ActivityLog::log('review_stock_transfer', "Review mutasi stok {$stock_transfer->nomor_transfer} telah diselesaikan.", $stock_transfer);

        return $this->responseSuccess(null, 'Status perlu review berhasil diselesaikan.');
    }
}
