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

    public function index(Request $request): JsonResponse
    {
        return $this->service->index($request);
    }

    public function show(Request $request, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->show($supplier_uid, $supplier_sales_uid, $request);
    }

    public function reject(Request $request, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->reject($supplier_uid, $supplier_sales_uid, $request);
    }

    public function order(Request $request, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->order($supplier_uid, $supplier_sales_uid, $request);
    }

    public function send(Request $request, string $supplier_uid, ?string $supplier_sales_uid = null): JsonResponse
    {
        return $this->service->send($supplier_uid, $supplier_sales_uid, $request);
    }
}
