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

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lookback_days' => ['nullable', 'integer', 'min:7', 'max:365'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $summary = $this->recommendationService->getRadarSummary($storeUid, $validated);

        return $this->responseSuccess($summary, 'Ringkasan rekomendasi harga berhasil dimuat.');
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'action' => ['nullable', 'string', Rule::in(['all', 'increase', 'decrease', 'stable', 'hold', 'uncached'])],
            'search' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'category_uid' => ['nullable', 'uuid'],
        ]);

        $storeUid = $this->recommendationService->resolveStoreUid();
        $paginator = $this->recommendationService->listRadarPaginated(
            $storeUid,
            [
                'action' => $validated['action'] ?? null,
                'search' => $validated['search'] ?? ($validated['q'] ?? null),
                'category_uid' => $validated['category_uid'] ?? null,
            ],
            (int) ($validated['per_page'] ?? 15),
            (int) ($validated['page'] ?? 1)
        );

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function calculateBulk(Request $request): JsonResponse
    {
        if ($request->has('only_stale') && ! is_bool($request->input('only_stale'))) {
            $parsed = filter_var($request->input('only_stale'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $request->merge(['only_stale' => $parsed]);
            }
        }
        if ($request->has('save_as_default') && ! is_bool($request->input('save_as_default'))) {
            $parsed = filter_var($request->input('save_as_default'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $request->merge(['save_as_default' => $parsed]);
            }
        }

        $validated = $request->validate([
            'product_uids' => ['nullable', 'array', 'max:500'],
            'product_uids.*' => ['required', 'uuid', 'exists:products,uid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'only_stale' => ['nullable', 'boolean'],
            'save_as_default' => ['nullable', 'boolean'],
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
