<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductPriceRecommendation;
use App\Services\PriceRecommendationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PriceRecommendationController extends Controller
{
    public function __construct(
        private readonly PriceRecommendationService $recommendationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['nullable', 'string', Rule::in(['all', 'increase', 'decrease', 'stable', 'hold', 'uncached'])],
            'search' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $radar = $this->recommendationService->listRadar($storeUid, [
            'action' => $validated['action'] ?? null,
            'search' => $validated['search'] ?? ($validated['q'] ?? null),
        ]);

        return $this->responseSuccess($radar, 'Radar rekomendasi harga berhasil dimuat.');
    }

    public function calculateBulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_uids' => ['nullable', 'array'],
            'product_uids.*' => ['required', 'uuid', 'exists:products,uid'],
            'margin_mode' => ['nullable', 'string', Rule::in(ProductPriceRecommendation::validMarginModes())],
            'rounding_step' => ['nullable', 'integer', Rule::in([1, 100, 500, 1000])],
            'min_change_threshold' => ['nullable', 'integer', 'min:0'],
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $result = $this->recommendationService->calculateBulk(
            $storeUid,
            $validated,
            $request->user()?->uid
        );

        return $this->responseSuccess($result, 'Kalkulasi ulang rekomendasi harga selesai.');
    }

    public function show(Request $request, string $product_uid): JsonResponse
    {
        $product = Product::findOrFail($product_uid);

        if ($request->has('refresh')) {
            $parsed = filter_var($request->query('refresh'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $request->merge(['refresh' => $parsed]);
            }
        }

        $validated = $request->validate([
            'refresh' => ['nullable', 'boolean'],
            'margin_mode' => ['nullable', 'string', Rule::in(ProductPriceRecommendation::validMarginModes())],
            'target_margin_percent' => ['nullable', 'numeric', 'min:-99', 'max:1000'],
            'rounding_step' => ['nullable', 'integer', Rule::in([1, 100, 500, 1000])],
            'min_change_threshold' => ['nullable', 'integer', 'min:0'],
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $result = $this->recommendationService->getOrCalculate(
            $product,
            $storeUid,
            array_merge($validated, ['refresh' => $request->boolean('refresh')]),
            $request->user()?->uid
        );

        return $this->responseSuccess($result, 'Rekomendasi harga produk berhasil dimuat.');
    }

    public function calculate(Request $request, string $product_uid): JsonResponse
    {
        $product = Product::findOrFail($product_uid);
        $validated = $request->validate([
            'margin_mode' => ['nullable', 'string', Rule::in(ProductPriceRecommendation::validMarginModes())],
            'target_margin_percent' => ['nullable', 'numeric', 'min:-99', 'max:1000'],
            'rounding_step' => ['nullable', 'integer', Rule::in([1, 100, 500, 1000])],
            'min_change_threshold' => ['nullable', 'integer', 'min:0'],
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $snapshot = $this->recommendationService->calculateAndStore(
            $product,
            $storeUid,
            $validated,
            $request->user()?->uid
        );

        return $this->responseSuccess([
            'recommendation' => $snapshot,
            'cache_hit' => false,
        ], 'Rekomendasi harga berhasil dihitung.');
    }

    public function apply(Request $request, string $product_uid): JsonResponse
    {
        $product = Product::findOrFail($product_uid);
        $validated = $request->validate([
            'recommendation_uid' => ['nullable', 'uuid', 'exists:product_price_recommendations,uid'],
            'final_selling_price' => ['nullable', 'integer', 'min:1'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $result = $this->recommendationService->apply(
            $product,
            $storeUid,
            $validated,
            $request->user()?->uid
        );

        return $this->responseSuccess($result, 'Harga jual final berhasil diterapkan.');
    }

    public function history(Request $request, string $product_uid): JsonResponse
    {
        $product = Product::findOrFail($product_uid);
        $storeUid = $this->recommendationService->resolveStoreUid();
        $logs = $this->recommendationService->history(
            $product,
            $storeUid,
            $request->integer('per_page', 15)
        );

        return $this->responsePaginated($logs);
    }
}
