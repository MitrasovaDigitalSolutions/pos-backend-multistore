<?php

namespace App\Http\Controllers\Api\V1\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\ProductUnitConversion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductUnitConversionController extends Controller
{
    /**
     * List unit conversions for a product.
     */
    public function index(string $productUid): JsonResponse
    {
        $conversions = ProductUnitConversion::where('product_uid', $productUid)->get();

        return $this->responseSuccess($conversions);
    }

    /**
     * Add unit conversion.
     */
    public function store(Request $request, string $productUid): JsonResponse
    {
        $validated = $request->validate([
            'unit_name' => 'required|string|max:255',
            'multiplier' => 'required|numeric|gt:0',
            'selling_price' => 'nullable|numeric|min:0',
        ]);

        $conversion = ProductUnitConversion::create([
            'product_uid' => $productUid,
            'unit_name' => $validated['unit_name'],
            'multiplier' => $validated['multiplier'],
            'selling_price' => $validated['selling_price'] ?? null,
        ]);

        return $this->responseSuccess($conversion, 'Konversi satuan berhasil ditambahkan.', 201);
    }

    /**
     * Delete unit conversion.
     */
    public function destroy(string $conversionUid): JsonResponse
    {
        $conversion = ProductUnitConversion::findOrFail($conversionUid);
        $conversion->delete();

        return $this->responseSuccess(null, 'Konversi satuan berhasil dihapus.');
    }
}
