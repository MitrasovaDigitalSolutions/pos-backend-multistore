<?php

namespace App\Exports;

use App\Models\Product;
use App\Support\StoreContext;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ProductExport implements FromQuery, WithHeadings, WithMapping
{

    public function query(): Builder
    {
        return Product::query()
            ->select([
                'uid',
                'category_uid',
                'brand_uid',
                'nama',
                'merek',
                'barcode',
                'stok',
                'harga_beli',
                'harga_jual',
                'margin',
                'status',
                'image_path',
                'is_jasa',
                'created_at',
            ])
            ->with(['productStores' => fn ($q) => $q->where('store_uid', StoreContext::uid())])
            ->orderBy('nama', 'asc');
    }

    public function headings(): array
    {
        return [
            'UID',
            'Category UID',
            'Brand UID',
            'Nama Produk',
            'Merek',
            'Barcode',
            'Stok',
            'Harga Beli',
            'Harga Jual',
            'Margin',
            'Status',
            'Image URL',
            'Jenis',
            'Tanggal Dibuat',
        ];
    }

    public function map($product): array
    {
        $ps = $product->productStores->first();

        return [
            $product->uid,
            $product->category_uid,
            $product->brand_uid,
            $product->nama,
            $product->merek,
            $product->barcode,
            $ps ? (int) $ps->stok : (int) $product->stok,
            $ps ? (int) $ps->harga_beli : (int) $product->harga_beli,
            $ps ? (int) $ps->harga_jual : (int) $product->harga_jual,
            $ps ? (float) $ps->margin : (float) $product->margin,
            $product->status,
            $product->image_url,
            $product->is_jasa ? 'Jasa' : 'Produk',
            $product->created_at ? $product->created_at->format('d-m-Y H:i') : '',
        ];
    }
}