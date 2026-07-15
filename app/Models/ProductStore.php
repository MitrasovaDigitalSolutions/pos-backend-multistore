<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductStore extends Model
{
    use BelongsToStore;
    protected $primaryKey = 'id';

    protected $fillable = [
        'product_uid',
        'store_uid',
        'stok',
        'harga_beli',
        'harga_jual',
        'harga_beli_avg',
        'margin',
        'status',
    ];

    protected $casts = [
        'stok' => 'decimal:3',
        'harga_beli' => 'integer',
        'harga_jual' => 'integer',
        'harga_beli_avg' => 'integer',
        'margin' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }
}

