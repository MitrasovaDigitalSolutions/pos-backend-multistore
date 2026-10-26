<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompoundedItemIngredient extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'compounded_item_uid',
        'product_uid',
        'nama_produk',
        'kuantitas',
        'dosis_per_kemasan',
        'harga_satuan',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'kuantitas' => 'float',
            'harga_satuan' => 'float',
            'subtotal' => 'float',
        ];
    }

    public function compoundedItem(): BelongsTo
    {
        return $this->belongsTo(CompoundedItem::class, 'compounded_item_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}
