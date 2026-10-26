<?php

namespace App\Http\Controllers\Api\V1\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\CompoundedItem;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompoundedItemController extends Controller
{
    /**
     * List compounded items for current store with search & pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $query = CompoundedItem::query()->with(['ingredients.product', 'sale']);

        if ($storeUid) {
            $query->whereHas('sale', function ($q) use ($storeUid) {
                $q->where('store_uid', $storeUid);
            });
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('nama_racikan', 'like', "%{$search}%")
                    ->orWhere('jenis_racikan', 'like', "%{$search}%")
                    ->orWhere('aturan_pakai', 'like', "%{$search}%");
            });
        }

        $perPage = min((int) $request->input('per_page', 15), 100);
        $items = $query->latest()->paginate($perPage);

        return $this->responsePaginated($items);
    }

    /**
     * Detail compounded item with ingredients and sale.
     */
    public function show(string $uid): JsonResponse
    {
        $item = CompoundedItem::with(['ingredients.product', 'sale', 'prescription'])->findOrFail($uid);

        return $this->responseSuccess($item);
    }
}
