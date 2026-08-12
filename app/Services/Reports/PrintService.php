<?php

namespace App\Services\Reports;

use App\Models\AppSetting;
use App\Models\Sale;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class PrintService
{
    public function __construct(
        protected BalanceSheetService $balanceSheetService,
        protected LabaRugiService $labaRugiService,
        protected PengeluaranService $pengeluaranService,
        protected PembelianService $pembelianService,
        protected PenjualanService $penjualanService,
        protected CentralReportService $centralReportService,
    ) {}

    public function printBalanceSheet(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->balanceSheetService->getBalanceSheetData($request);
        $data['orientation'] = $orientation;
        $data['paper_size'] = $paperSize;
        $data['detail_revenue'] = (bool) $request->input('detail_revenue', 0);
        $data['detail_expense'] = (bool) $request->input('detail_expense', 0);
        $data['detail_hpp'] = (bool) $request->input('detail_hpp', 0);
        $data['detail_shu'] = (bool) $request->input('detail_shu', 0);

        $pdf = Pdf::loadView('balance-sheet-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-neraca.pdf');
    }

    public function printLabaRugi(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->labaRugiService->getLabaRugiData($request);

        $pdf = Pdf::loadView('laba-rugi-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-laba-rugi.pdf');
    }

    public function printPengeluaran(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->pengeluaranService->getPengeluaranData($request);

        $pdf = Pdf::loadView('pengeluaran-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-pengeluaran.pdf');
    }

    public function printPembelian(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->pembelianService->getPembelianData($request);

        $pdf = Pdf::loadView('pembelian-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-pembelian.pdf');
    }

    public function printPenjualan(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        $orientation = $request->input('orientation', 'portrait');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->penjualanService->getPenjualanData($request);

        $pdf = Pdf::loadView('penjualan-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-penjualan.pdf');
    }

    public function printCentralStores(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        // Wide 10-column comparison table → landscape reads better by default.
        $orientation = $request->input('orientation', 'landscape');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->centralReportService->getStoresComparisonData($request);
        $data['orientation'] = $orientation;
        $data['paper_size'] = $paperSize;

        $pdf = Pdf::loadView('central-stores-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-terpusat-perbandingan-cabang.pdf');
    }

    public function printCentralProducts(Request $request)
    {
        $paperSize = $request->input('paper_size', 'A4');
        // Wide product table (barcode, prices, stock) → landscape by default.
        $orientation = $request->input('orientation', 'landscape');

        if ($paperSize === 'F4') {
            $resolvedPaper = [0, 0, 612.00, 936.00];
        } else {
            $resolvedPaper = strtolower($paperSize);
        }

        $data = $this->centralReportService->getProductsPerStoreData($request);
        $data['orientation'] = $orientation;
        $data['paper_size'] = $paperSize;

        $pdf = Pdf::loadView('central-products-print', $data);
        $pdf->setPaper($resolvedPaper, $orientation);
        $pdf->setOption('isRemoteEnabled', true);
        return $pdf->stream('laporan-terpusat-produk-per-cabang.pdf');
    }

    public function printStrukKasir(Sale $sale_uid)
    {
        $settings = AppSetting::query()
        ->whereIn('key', ['app_name', 'app_address', 'app_phone'])
        ->pluck('value', 'key');

        $sale_uid->load(['items.product', 'user', 'member']);

        return response()->json([
            'sale' => $sale_uid,
            'setting' => $settings
        ]);
    }

    public function printSuratJalan(\App\Models\StockTransfer $transfer)
    {
        $transfer->load(['items.product', 'sourceStore', 'destinationStore']);

        $pdf = Pdf::loadView('surat-jalan-print', ['transfer' => $transfer]);
        $pdf->setPaper('a4', 'portrait');
        $pdf->setOption('isRemoteEnabled', true);

        return $pdf->stream('surat-jalan-' . $transfer->nomor_transfer . '.pdf');
    }
}
