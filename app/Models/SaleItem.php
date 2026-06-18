<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sale_id',
        'product_id',
        'nama_produk',
        'barcode',
        'harga_satuan',
        'harga_beli',
        'kuantitas',
        'subtotal',
        'is_taxable',
        'diskon_item',
    ];

    protected function casts(): array
    {
        return [
            'sale_id' => 'integer',
            'product_id' => 'integer',
            'harga_satuan' => 'integer',
            'harga_beli' => 'integer',
            'kuantitas' => 'integer',
            'subtotal' => 'integer',
            'is_taxable' => 'boolean',
            'diskon_item' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
