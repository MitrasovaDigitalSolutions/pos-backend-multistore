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

    private function transferQuery(Request $request, ?string $direction = null, ?string $status = null)
    {
        $storeUid = StoreContext::uid();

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

        if ($sourceUid = $request->input('source')) {
            $query->where('store_uid_source', $sourceUid);
        }
        if ($destUid = $request->input('destination')) {
            $query->where('store_uid_destination', $destUid);
        }
        if ($request->filled('created_from')) {
            $query->whereDate('created_at', '>=', $request->input('created_from'));
        }
        if ($request->filled('created_to')) {
            $query->whereDate('created_at', '<=', $request->input('created_to'));
        }

        if ($status !== null) {
            $query->where('status', $status);
        } elseif ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('status_penerimaan')) {
            $query->where('status_penerimaan', $request->input('status_penerimaan'));
        }

        return $query->latest()->paginate($request->input('per_page', 15));
    }

    public function index(Request $request): JsonResponse
    {
        return $this->responsePaginated($this->transferQuery($request, $request->input('direction'), $request->input('status')));
    }

    public function outgoing(Request $request): JsonResponse
    {
        return $this->responsePaginated($this->transferQuery($request, 'outgoing', $request->input('status')));
    }

    public function incoming(Request $request): JsonResponse
    {
        return $this->responsePaginated($this->transferQuery($request, 'incoming', $request->input('status')));
    }

    public function validations(Request $request): JsonResponse
    {
        return $this->responsePaginated($this->transferQuery($request, 'outgoing', 'menunggu_validasi'));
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

    public function update(StoreStockTransferRequest $request, StockTransfer $stock_transfer): JsonResponse
    {
        return $this->service->update($stock_transfer, $request->validated());
    }

    public function finalize(StockTransfer $stock_transfer): JsonResponse
    {
        return $this->service->finalize($stock_transfer);
    }

    public function receiveItem(StockTransfer $stock_transfer, \App\Models\StockTransferItem $item, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:received,rejected'],
            'jenis_selisih' => ['nullable', 'in:salah_input,rusak,hilang'],
            'kuantitas_diterima' => ['nullable', 'numeric', 'min:0'],
            'keterangan' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->service->receiveItem($stock_transfer, $item, $validated);
    }

    public function validateItem(StockTransfer $stock_transfer, \App\Models\StockTransferItem $item, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jenis' => ['nullable', 'in:retur,koreksi'],
            'kuantitas_return' => ['nullable', 'numeric', 'min:0'],
            'setujui' => ['nullable', 'boolean'],
            'keterangan' => ['nullable', 'string', 'max:500'],
        ]);
        return $this->service->validateItem($stock_transfer, $item, $validated);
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
}
