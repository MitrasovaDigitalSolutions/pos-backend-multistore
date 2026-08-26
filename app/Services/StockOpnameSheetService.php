<?php

namespace App\Services;

use App\Exports\StockOpnameSheetExport;
use App\Models\Product;
use App\Support\StoreContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StockOpnameSheetService
{
    /**
     * Query produk aktif (non-jasa, non-arsip) terurut kategori lalu nama.
     * Mendukung multistore dengan mengambil stok dari product_stores jika storeUid tersedia.
     */
    public static function productsQuery(?string $categoryFilter = null, ?string $storeUid = null): Builder
    {
        $multistore = StoreContext::enabled();
        $storeUid = $storeUid ?? Product::resolvedStoreUid();

        $query = Product::query()
            ->with(['category'])
            ->where(function ($q) {
                $q->where('products.is_jasa', false)->orWhereNull('products.is_jasa');
            })
            ->whereNull('products.archived_at')
            ->leftJoin('categories', 'products.category_uid', '=', 'categories.uid')
            ->select([
                'products.uid',
                'products.nama',
                'products.barcode',
                'products.category_uid',
                'categories.nama as category_nama',
            ])
            ->orderByRaw('COALESCE(categories.nama, \'zzz\') ASC')
            ->orderBy('products.nama', 'asc');

        if ($multistore && $storeUid) {
            $query->leftJoin('product_stores', function ($join) use ($storeUid) {
                $join->on('product_stores.product_uid', '=', 'products.uid')
                    ->where('product_stores.store_uid', '=', $storeUid);
            });
            $query->addSelect([
                \Illuminate\Support\Facades\DB::raw('COALESCE(product_stores.stok, products.stok, 0) as stok'),
            ]);
        } else {
            $query->addSelect([
                \Illuminate\Support\Facades\DB::raw('COALESCE(products.stok, 0) as stok'),
            ]);
        }

        if ($categoryFilter) {
            $query->where(function ($q) use ($categoryFilter) {
                $q->where('categories.uid', $categoryFilter)
                  ->orWhere('categories.nama', 'like', "%{$categoryFilter}%");
            });
        }

        return $query;
    }

    public static function pdfResponse(?string $categoryFilter = null, ?string $storeUid = null): \Symfony\Component\HttpFoundation\Response
    {
        // ponytail: DomPDF butuh ~4-5x ukuran data; default container 128M
        // OOM saat katalog besar — naikkan hanya untuk proses render ini.
        ini_set('memory_limit', '512M');

        $products = self::productsQuery($categoryFilter, $storeUid)->get();

        abort_if($products->isEmpty(), 404, 'Tidak ada data produk untuk dicetak.');

        $pdf = Pdf::loadView('pdf.stock_opname_sheet', [
            'date' => Carbon::now()->isoFormat('D MMMM Y'),
            'products' => $products,
            'totalProducts' => $products->count(),
        ]);
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download('stock_opname_sheet_' . date('Ymd_His') . '.pdf');
    }

    public static function xlsxResponse(?string $categoryFilter = null, ?string $storeUid = null): BinaryFileResponse
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', '300');

        return Excel::download(
            new StockOpnameSheetExport($categoryFilter, $storeUid),
            'stock_opname_sheet_' . date('Ymd_His') . '.xlsx'
        );
    }
}
