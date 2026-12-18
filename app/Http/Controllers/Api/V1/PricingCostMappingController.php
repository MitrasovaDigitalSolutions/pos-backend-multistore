<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PricingCostComponentMapping;
use App\Services\PricingCostMappingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PricingCostMappingController extends Controller
{
    public function __construct(
        private readonly PricingCostMappingService $mappingService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $storeUid = $this->mappingService->resolveStoreUid();
        $board = $this->mappingService->getBoard(
            $storeUid,
            (int) ($validated['lookback_days'] ?? 30),
            $validated['as_of_date'] ?? null
        );

        return $this->responseSuccess($board, 'Pemetaan komponen biaya harga berhasil dimuat.');
    }

    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.expense_category_uid' => ['required', 'uuid', 'exists:expense_categories,uid'],
            'mappings.*.cost_component' => ['nullable', 'string', Rule::in(PricingCostComponentMapping::validComponents())],
            'mappings.*.catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $storeUid = $this->mappingService->resolveStoreUid();
        $board = $this->mappingService->syncMappings(
            $storeUid,
            $validated['mappings'],
            $request->user()?->uid
        );

        return $this->responseSuccess($board, 'Pemetaan komponen biaya harga berhasil disimpan.');
    }
}
