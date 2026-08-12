<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ConsignmentReceiving;
use App\Services\ConsignmentService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsignmentController extends Controller
{
    public function __construct(private readonly ConsignmentService $consignmentService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = ConsignmentReceiving::query()
            ->with(['items.product', 'user', 'supplier_relationship'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('supplier_uid'), fn ($q) => $q->where('supplier_uid', $request->string('supplier_uid')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->string('search');
                $likeOperator = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $q->where(function ($sub) use ($search, $likeOperator) {
                    $sub->where('nomor_konsinyasi', $likeOperator, "%{$search}%")
                        ->orWhere('supplier', $likeOperator, "%{$search}%");
                });
            });

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['created_at', 'tanggal_terima', 'nomor_konsinyasi', 'status'];

        if (in_array($sortBy, $allowedSort)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $receivings = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($receivings);
    }

    public function show(string $consignment_receiving_uid): JsonResponse
    {
        $receiving = ConsignmentReceiving::with(['items.product', 'user', 'supplier_relationship', 'payments.cashAccount'])
            ->find($consignment_receiving_uid);

        if (!$receiving) {
            return response()->json(['message' => 'Data konsinyasi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($receiving);

        return $this->responseSuccess($receiving);
    }

    public function returnableItems(string $consignment_receiving_uid): JsonResponse
    {
        return $this->consignmentService->returnableItems($consignment_receiving_uid);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->consignmentService->store($request);
    }

    public function update(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        return $this->consignmentService->update($consignment_receiving_uid, $request);
    }

    public function destroy(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        return $this->consignmentService->destroy($consignment_receiving_uid, $request);
    }

    public function complete(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        return $this->consignmentService->complete($consignment_receiving_uid, $request);
    }

    public function void(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        return $this->consignmentService->void($consignment_receiving_uid, $request);
    }

    public function payment(string $consignment_receiving_uid, Request $request): JsonResponse
    {
        return $this->consignmentService->createPayment($consignment_receiving_uid, $request);
    }

    public function comparePrices(Request $request): JsonResponse
    {
        return $this->consignmentService->comparePrices($request);
    }

    public function scan(Request $request): JsonResponse
    {
        return $this->consignmentService->scan($request);
    }

    public function paymentIndex(Request $request): JsonResponse
    {
        $query = \App\Models\ConsignmentPayment::query()
            ->with(['receiving', 'user', 'cashAccount']);

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['created_at', 'tanggal_bayar', 'nomor_pembayaran'];

        if (in_array($sortBy, $allowedSort)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $payments = $query->paginate($request->integer('per_page', 15));

        // ponytail: satu endpoint untuk halaman pembayaran — riwayat bayar + daftar
        // sesi yang masih berhutang (untuk dipilih dibayar). Frontend cukup satu fetch.
        return response()->json([
            'data' => [
                'payments' => $payments->items(),
                'outstanding' => $this->consignmentService->outstandingList(),
            ],
            'meta' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
            ],
            'message' => 'OK',
            'status' => 'success',
        ]);
    }
}
