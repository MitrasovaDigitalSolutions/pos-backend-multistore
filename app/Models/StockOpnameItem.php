<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameItem extends Model
{
    use BelongsToStore;
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'stock_opname_uid',
        'product_uid',
        'brand_uid',
        'category_uid',
        'stok_sistem',
        'stok_fisik',
        'selisih',
        'alasan',
    ];

    protected $casts = [
        'stok_sistem' => 'float',
        'stok_fisik' => 'float',
        'selisih' => 'float',
    ];

    public function opname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class, 'stock_opname_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_uid', 'uid');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_uid', 'uid');
    }
}

