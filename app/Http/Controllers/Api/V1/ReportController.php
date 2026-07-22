<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Services\Reports\BalanceSheetService;
use App\Services\Reports\GeneralLedgerService;
use App\Services\Reports\LabaRugiService;
use App\Services\Reports\PembelianService;
use App\Services\Reports\PenjualanService;
use App\Services\Reports\PengeluaranService;
use App\Services\Reports\PrintService;
use App\Services\Reports\SummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(
        protected SummaryService $summaryService,
        protected BalanceSheetService $balanceSheetService,
        protected GeneralLedgerService $generalLedgerService,
        protected LabaRugiService $labaRugiService,
        protected PengeluaranService $pengeluaranService,
        protected PembelianService $pembelianService,
        protected PenjualanService $penjualanService,
        protected PrintService $printService,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        return $this->summaryService->summary($request);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        return $this->balanceSheetService->balanceSheet($request);
    }

    public function printBalanceSheet(Request $request)
    {
        return $this->printService->printBalanceSheet($request);
    }

    public function generalLedger(Request $request): JsonResponse
    {
        return $this->generalLedgerService->ledger($request);
    }

    public function generalLedgerUnbalanced(Request $request): JsonResponse
    {
        return $this->generalLedgerService->ledgerUnbalanced($request);
    }

    public function daily(Request $request): JsonResponse
    {
        return $this->summaryService->daily($request);
    }

    public function chartHistories(Request $request): JsonResponse
    {
        return $this->summaryService->chartHistories($request);
    }

    public function salesJasaVsProduct(Request $request): JsonResponse
    {
        return $this->summaryService->salesJasaVsProduct($request);
    }

    public function salesByCategory(Request $request): JsonResponse
    {
        return $this->summaryService->salesByCategory($request);
    }

    public function labaRugi(Request $request): JsonResponse
    {
        return $this->labaRugiService->labaRugi($request);
    }

    public function printLabaRugi(Request $request)
    {
        return $this->printService->printLabaRugi($request);
    }

    public function pengeluaran(Request $request): JsonResponse
    {
        return $this->pengeluaranService->pengeluaran($request);
    }

    public function printPengeluaran(Request $request)
    {
        return $this->printService->printPengeluaran($request);
    }

    public function pembelian(Request $request): JsonResponse
    {
        return $this->pembelianService->pembelian($request);
    }

    public function printPembelian(Request $request)
    {
        return $this->printService->printPembelian($request);
    }

    public function penjualan(Request $request): JsonResponse
    {
        return $this->penjualanService->penjualan($request);
    }

    public function printPenjualan(Request $request)
    {
        return $this->printService->printPenjualan($request);
    }

    public function printStrukKasir(Sale $sale_uid)
    {
        return $this->printService->printStrukKasir($sale_uid);
    }
}
