<?php

namespace App\Exports;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ProductTemplate implements WithHeadings
{
    public function headings(): array
    {
        return [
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
}