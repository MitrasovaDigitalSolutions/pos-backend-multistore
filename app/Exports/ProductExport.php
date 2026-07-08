<?php

namespace App\Exports;

use App\Models\Product;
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
        return [
            $product->uid,
            $product->category_uid,
            $product->brand_uid,
            $product->nama,
            $product->merek,
            $product->barcode,
            (int) $product->stok,
            (int) $product->harga_beli,
            (int) $product->harga_jual,
            (float) $product->margin,
            $product->status,
            $product->image_url,
            $product->is_jasa ? 'Jasa' : 'Produk',
            $product->created_at ? $product->created_at->format('d-m-Y H:i') : '',
        ];
    }
}