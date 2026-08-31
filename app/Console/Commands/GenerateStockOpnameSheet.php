<?php

namespace App\Console\Commands;

use App\Exports\StockOpnameSheetExport;
use App\Services\StockOpnameSheetService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Maatwebsite\Excel\Facades\Excel;

class GenerateStockOpnameSheet extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'stock:generate-opname-sheet 
                            {--output= : Path file output} 
                            {--format=pdf : Format output: pdf atau xlsx} 
                            {--category= : Filter berdasarkan nama atau UID kategori}
                            {--store= : Filter berdasarkan UID toko (multistore)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate lembar cetak formulir stock opname dalam format PDF atau Excel (XLSX)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Mengambil data produk...');

        $categoryFilter = $this->option('category');
        $storeUid = $this->option('store');
        $format = strtolower($this->option('format') ?: 'pdf');

        if (!in_array($format, ['pdf', 'xlsx', 'excel'])) {
            $this->error('Format tidak valid. Gunakan "pdf" atau "xlsx".');
            return Command::FAILURE;
        }

        $extension = ($format === 'pdf') ? 'pdf' : 'xlsx';
        $outputPath = $this->option('output') ?: storage_path('app/stock_opname_sheet_' . date('Ymd_His') . '.' . $extension);

        // Pastikan folder output ada
        $dir = dirname($outputPath);
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        if ($format === 'xlsx' || $format === 'excel') {
            $this->info('Mengekspor ke Excel...');
            Excel::store(new StockOpnameSheetExport($categoryFilter, $storeUid), basename($outputPath), 'local', \Maatwebsite\Excel\Excel::XLSX);

            $storedFullPath = storage_path('app/private/' . basename($outputPath));
            if (!File::exists($storedFullPath)) {
                $storedFullPath = storage_path('app/' . basename($outputPath));
            }

            if (File::exists($storedFullPath) && $storedFullPath !== $outputPath) {
                File::move($storedFullPath, $outputPath);
            }

            $this->info("Excel berhasil dibuat di: {$outputPath}");
            return Command::SUCCESS;
        }

        $products = StockOpnameSheetService::productsQuery($categoryFilter, $storeUid)->get();

        if ($products->isEmpty()) {
            $this->warn('Tidak ada data produk yang ditemukan.');
            return Command::FAILURE;
        }

        $totalProducts = $products->count();
        $this->info("Ditemukan {$totalProducts} produk.");
        $this->info('Merender file PDF...');

        $data = [
            'date' => Carbon::now()->isoFormat('D MMMM Y'),
            'products' => $products,
            'totalProducts' => $totalProducts,
        ];

        $pdf = Pdf::loadView('pdf.stock_opname_sheet', $data);
        $pdf->setPaper('a4', 'portrait');

        $pdf->save($outputPath);

        $this->info("PDF berhasil dibuat di: {$outputPath}");

        return Command::SUCCESS;
    }
}
