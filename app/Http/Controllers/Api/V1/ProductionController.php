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
        $query = Production::with([
            'materials.product',
            'outputs.product',
            'additionalCosts.expenseCategory.coa',
            'additionalCosts.expense',
            'cashAccount',
            'user',
        ])
            ->orderByDesc('tanggal_mulai')
            ->orderByDesc('created_at');

        // Filter tanggal legacy / tanggal mulai
        if ($request->filled('dari')) {
            $query->whereDate('tanggal_mulai', '>=', $request->string('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('tanggal_mulai', '<=', $request->string('sampai'));
        }
        if ($request->filled('dari_mulai')) {
            $query->whereDate('tanggal_mulai', '>=', $request->string('dari_mulai'));
        }
        if ($request->filled('sampai_mulai')) {
            $query->whereDate('tanggal_mulai', '<=', $request->string('sampai_mulai'));
        }
        if ($request->filled('dari_selesai')) {
            $query->whereDate('tanggal_selesai', '>=', $request->string('dari_selesai'));
        }
        if ($request->filled('sampai_selesai')) {
            $query->whereDate('tanggal_selesai', '<=', $request->string('sampai_selesai'));
        }

        if ($request->filled('q')) {
            $query->where('nomor_produksi', 'ilike', '%' . $request->string('q') . '%');
        }
        if ($request->filled('status') && $request->string('status') !== 'all') {
            $query->where('status', $request->string('status'));
        }

        $productions = $query->paginate($request->integer('per_page', 20));

        return $this->responsePaginated($productions);
    }

    public function show(string $production_uid): JsonResponse
    {
        $production = Production::with([
            'materials.product',
            'outputs.product',
            'additionalCosts.expenseCategory.coa',
            'additionalCosts.expense',
            'cashAccount',
            'user',
        ])
            ->where('uid', $production_uid)
            ->first();

        if (! $production) {
            return $this->responseError('Produksi tidak ditemukan.', 404);
        }

        return $this->responseSuccess($production, 'Detail produksi berhasil dimuat.');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->productionService->store($request);
    }

    public function calculateBom(Request $request): JsonResponse
    {
        return $this->productionService->calculateBom($request);
    }

    public function calculatePreview(Request $request): JsonResponse
    {
        return $this->productionService->calculatePreview($request);
    }

    public function update(string $production_uid, Request $request): JsonResponse
    {
        return $this->productionService->update($production_uid, $request);
    }

    public function finalize(string $production_uid, Request $request): JsonResponse
    {
        return $this->productionService->finalize($production_uid, $request);
    }

    public function destroy(string $production_uid): JsonResponse
    {
        return $this->productionService->destroy($production_uid);
    }

    public function void(string $production_uid, Request $request): JsonResponse
    {
        return $this->productionService->void($production_uid, $request);
    }
}
