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

    public function show(Request $request, string $summary_uid): JsonResponse
    {
        return $this->service->show($summary_uid, $request);
    }

    public function reject(Request $request, string $summary_uid): JsonResponse
    {
        return $this->service->reject($summary_uid, $request);
    }

    public function order(Request $request, string $summary_uid): JsonResponse
    {
        return $this->service->order($summary_uid, $request);
    }

    public function send(Request $request, string $summary_uid): JsonResponse
    {
        return $this->service->send($summary_uid, $request);
    }
}
