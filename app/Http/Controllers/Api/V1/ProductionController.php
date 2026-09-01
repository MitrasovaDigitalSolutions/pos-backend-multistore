<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Production;
use App\Services\ProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductionController extends Controller
{
    public function __construct(private ProductionService $productionService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = Production::with(['materials.product', 'outputs.product', 'user'])
            ->orderByDesc('tanggal')
            ->orderByDesc('created_at');

        if ($request->filled('dari')) {
            $query->whereDate('tanggal', '>=', $request->string('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('tanggal', '<=', $request->string('sampai'));
        }
        if ($request->filled('q')) {
            $query->where('nomor_produksi', 'ilike', '%' . $request->string('q') . '%');
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $productions = $query->paginate($request->integer('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => $productions,
        ]);
    }

    public function show(string $production_uid): JsonResponse
    {
        $production = Production::with(['materials.product', 'outputs.product', 'user'])
            ->where('uid', $production_uid)
            ->first();

        if (! $production) {
            return response()->json(['message' => 'Produksi tidak ditemukan.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $production,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->productionService->store($request);
    }
}
