<?php

namespace App\Http\Controllers\Api\V1\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Prescription;
use App\Models\PrescriptionHistory;
use App\Models\PrescriptionIngredient;
use App\Models\Product;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PrescriptionController extends Controller
{
    /**
     * List saved racikan templates for the store with search.
     */
    public function index(Request $request): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $query = Prescription::query()->with('ingredients');

        if ($storeUid) {
            $query->where('store_uid', $storeUid);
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
        $prescriptions = $query->latest()->paginate($perPage);

        return $this->responsePaginated($prescriptions);
    }

    /**
     * Save a new racikan template with ingredients.
     */
    public function store(Request $request): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid ?? $request->user()?->stores()->first()?->uid);

        $validated = $request->validate([
            'nama_racikan' => 'required|string|max:255',
            'jenis_racikan' => 'nullable|string|max:50',
            'aturan_pakai' => 'nullable|string',
            'tuslah_fee' => 'nullable|numeric|min:0',
            'embalase_fee' => 'nullable|numeric|min:0',
            'ingredients' => 'required|array|min:1',
            'ingredients.*.product_uid' => 'required|string',
            'ingredients.*.nama_produk' => 'nullable|string',
            'ingredients.*.kuantitas' => 'required|numeric|min:0.0001',
            'ingredients.*.dosis' => 'nullable|string',
        ]);

        $prescription = DB::transaction(function () use ($validated, $storeUid) {
            $template = Prescription::create([
                'store_uid' => $storeUid,
                'nama_racikan' => $validated['nama_racikan'],
                'jenis_racikan' => $validated['jenis_racikan'] ?? 'puyer',
                'aturan_pakai' => $validated['aturan_pakai'] ?? null,
                'tuslah_fee' => (float) ($validated['tuslah_fee'] ?? 0),
                'embalase_fee' => (float) ($validated['embalase_fee'] ?? 0),
            ]);

            foreach ($validated['ingredients'] as $ing) {
                $prod = Product::find($ing['product_uid']);
                PrescriptionIngredient::create([
                    'prescription_uid' => $template->uid,
                    'product_uid' => $ing['product_uid'],
                    'nama_produk' => $ing['nama_produk'] ?? $prod?->nama ?? 'Unknown',
                    'kuantitas' => (float) $ing['kuantitas'],
                    'dosis' => $ing['dosis'] ?? null,
                ]);
            }

            return $template->load('ingredients');
        });

        return $this->responseSuccess($prescription, 'Template racikan berhasil disimpan.', 201);
    }

    /**
     * Detail of a racikan template.
     */
    public function show(string $uid): JsonResponse
    {
        $prescription = Prescription::with(['ingredients.product', 'store'])->findOrFail($uid);

        return $this->responseSuccess($prescription);
    }

    /**
     * Delete a racikan template.
     */
    public function destroy(string $uid): JsonResponse
    {
        $prescription = Prescription::findOrFail($uid);
        $prescription->delete();

        return $this->responseSuccess(null, 'Template racikan berhasil dihapus.');
    }

    /**
     * List sold racikan history with pagination, search, eager load ingredients and sale.
     */
    public function history(Request $request): JsonResponse
    {
        $storeUid = StoreContext::enabled() && StoreContext::uid()
            ? StoreContext::uid()
            : ($request->header('X-Store-UID') ?? $request->user()?->store_uid);

        $query = PrescriptionHistory::query()->with(['ingredients.product', 'sale']);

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
        $history = $query->latest()->paginate($perPage);

        return $this->responsePaginated($history);
    }
}
