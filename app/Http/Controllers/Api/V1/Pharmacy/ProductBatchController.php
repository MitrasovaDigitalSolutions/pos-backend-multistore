<?php

namespace App\Http\Controllers\Api\V1\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\ProductBatch;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductBatchController extends Controller
{
    /**
     * Get all batches for product in current store (with filters status, search).
     */
    public function index(Request $request, string $productUid): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $query = ProductBatch::query()
            ->where('product_uid', $productUid);

        if ($storeUid) {
            $query->where('store_uid', $storeUid);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where('batch_number', 'like', "%{$search}%");
        }

        $batches = $query->orderBy('expired_date', 'asc')->get();

        return $this->responseSuccess($batches);
    }

    /**
     * Create batch for a product.
     */
    public function store(Request $request, string $productUid): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $validated = $request->validate([
            'batch_number' => 'required|string|max:255',
            'expired_date' => 'required|date',
            'initial_stock' => 'required|numeric|min:0',
            'current_stock' => 'nullable|numeric|min:0',
            'buy_price' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|in:active,expired,depleted',
        ]);

        $initialStock = (float) $validated['initial_stock'];
        $currentStock = isset($validated['current_stock']) ? (float) $validated['current_stock'] : $initialStock;

        $batch = ProductBatch::create([
            'store_uid' => $storeUid,
            'product_uid' => $productUid,
            'batch_number' => $validated['batch_number'],
            'expired_date' => $validated['expired_date'],
            'initial_stock' => $initialStock,
            'current_stock' => $currentStock,
            'buy_price' => $validated['buy_price'] ?? null,
            'status' => $validated['status'] ?? 'active',
        ]);

        return $this->responseSuccess($batch, 'Batch berhasil ditambahkan.', 201);
    }

    /**
     * Update batch details.
     */
    public function update(Request $request, string $batchUid): JsonResponse
    {
        $batch = ProductBatch::findOrFail($batchUid);

        $validated = $request->validate([
            'batch_number' => 'sometimes|required|string|max:255',
            'expired_date' => 'sometimes|required|date',
            'current_stock' => 'nullable|numeric|min:0',
            'initial_stock' => 'nullable|numeric|min:0',
            'buy_price' => 'nullable|numeric|min:0',
            'status' => 'sometimes|required|string|in:active,expired,depleted',
        ]);

        $batch->update($validated);

        return $this->responseSuccess($batch, 'Batch berhasil diperbarui.');
    }
}
