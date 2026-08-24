<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class GenerateStockOpnameSheet extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'stock:generate-opname-sheet {--output= : Path file output PDF} {--category= : Filter berdasarkan nama atau UID kategori}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate lembar cetak formulir stock opname per kategori dalam format PDF';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Mengambil data produk dan kategori...');

        $categoryFilter = $this->option('category');
        $outputPath = $this->option('output') ?: storage_path('app/stock_opname_sheet_' . date('Ymd_His') . '.pdf');

        $categoriesQuery = Category::query()->orderBy('nama', 'asc');

        if ($categoryFilter) {
            $categoriesQuery->where(function ($q) use ($categoryFilter) {
                $q->where('uid', $categoryFilter)
                  ->orWhere('nama', 'like', "%{$categoryFilter}%");
            });
        }

        $categories = $categoriesQuery->get();

        $categoryData = [];

        // 1. Kelompokkan per kategori yang terdaftar
        foreach ($categories as $cat) {
            $products = Product::query()
                ->where('category_uid', $cat->uid)
                ->where(function ($q) {
                    $q->where('is_jasa', false)->orWhereNull('is_jasa');
                })
                ->whereNull('archived_at')
                ->orderBy('nama', 'asc')
                ->get();

            if ($products->isNotEmpty()) {
                $categoryData[] = [
                    'name' => $cat->nama,
                    'products' => $products,
                ];
            }
        }

        // 2. Produk tanpa kategori (jika tidak sedang difilter spesifik)
        if (! $categoryFilter) {
            $uncategorizedProducts = Product::query()
                ->whereNull('category_uid')
                ->where(function ($q) {
                    $q->where('is_jasa', false)->orWhereNull('is_jasa');
                })
                ->whereNull('archived_at')
                ->orderBy('nama', 'asc')
                ->get();

            if ($uncategorizedProducts->isNotEmpty()) {
                $categoryData[] = [
                    'name' => 'Tanpa Kategori',
                    'products' => $uncategorizedProducts,
                ];
            }
        }

        if (empty($categoryData)) {
            $this->warn('Tidak ada data produk yang ditemukan.');
            return Command::FAILURE;
        }

        $totalProducts = collect($categoryData)->sum(fn($c) => $c['products']->count());
        $this->info("Ditemukan {$totalProducts} produk dalam " . count($categoryData) . " kategori.");
        foreach ($categoryData as $c) {
            $this->line("- {$c['name']}: {$c['products']->count()} produk");
        }
        $this->info('Merender file PDF...');

        $data = [
            'date' => Carbon::now()->isoFormat('D MMMM Y'),
            'categories' => $categoryData,
        ];

        $pdf = Pdf::loadView('pdf.stock_opname_sheet', $data);
        $pdf->setPaper('a4', 'portrait');

        // Pastikan folder output ada
        $dir = dirname($outputPath);
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $pdf->save($outputPath);

        $this->info("PDF berhasil dibuat di: {$outputPath}");

        return Command::SUCCESS;
    }
}
