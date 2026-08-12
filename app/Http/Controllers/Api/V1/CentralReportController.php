<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Reports\CentralReportService;
use App\Services\Reports\PrintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Centralized (multi-store) reporting for HQ.
 *
 * These endpoints aggregate data from ALL branches and therefore do NOT
 * require an X-Store-UID header (no store.context middleware). Access is
 * gated by the regular view_reports permission.
 */
class CentralReportController extends Controller
{
    public function __construct(
        protected CentralReportService $centralReportService,
        protected PrintService $printService,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        return $this->centralReportService->overview($request);
    }

    public function stores(Request $request): JsonResponse
    {
        return $this->centralReportService->storesComparison($request);
    }

    public function salesTrend(Request $request): JsonResponse
    {
        return $this->centralReportService->salesTrend($request);
    }

    public function inventory(Request $request): JsonResponse
    {
        return $this->centralReportService->inventory($request);
    }

    public function printStores(Request $request)
    {
        return $this->printService->printCentralStores($request);
    }
    public function printProducts(Request $request)
    {
        return $this->printService->printCentralProducts($request);
    }
}
