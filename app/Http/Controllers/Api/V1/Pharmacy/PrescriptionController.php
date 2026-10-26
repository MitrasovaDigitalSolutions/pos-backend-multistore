<?php

namespace App\Http\Controllers\Api\V1\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Prescription;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrescriptionController extends Controller
{
    /**
     * List prescriptions with pagination and search.
     */
    public function index(Request $request): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $query = Prescription::query()->with('sale');

        if ($storeUid) {
            $query->where('store_uid', $storeUid);
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('patient_name', 'like', "%{$search}%")
                    ->orWhere('doctor_name', 'like', "%{$search}%")
                    ->orWhere('doctor_sip', 'like', "%{$search}%");
            });
        }

        $perPage = min((int) $request->input('per_page', 15), 100);
        $prescriptions = $query->latest('prescription_date')->paginate($perPage);

        return $this->responsePaginated($prescriptions);
    }

    /**
     * Prescription detail with sale relation.
     */
    public function show(string $uid): JsonResponse
    {
        $prescription = Prescription::with(['sale.items.product', 'store'])->findOrFail($uid);

        return $this->responseSuccess($prescription);
    }
}
