<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RequestTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RequestTransferController extends Controller
{
    public function __construct(private RequestTransferService $service) {}

    public function store(Request $request): JsonResponse
    {
        return $this->service->store($request);
    }

    /** Summary permintaan masuk (saya = request_to). */
    public function incoming(Request $request): JsonResponse
    {
        return $this->service->incoming($request);
    }

    /** Summary permintaan keluar (saya = request_by). */
    public function outgoing(Request $request): JsonResponse
    {
        return $this->service->outgoing($request);
    }

    public function show(Request $request, string $request_to, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->show($request_to, $supplier_uid, $supplier_sales_uid, $request);
    }

    public function reject(Request $request, string $request_to, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->reject($request_to, $supplier_uid, $supplier_sales_uid, $request);
    }

    public function order(Request $request, string $request_to, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->order($request_to, $supplier_uid, $supplier_sales_uid, $request);
    }

    public function send(Request $request, string $request_to, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->send($request_to, $supplier_uid, $supplier_sales_uid, $request);
    }
}
