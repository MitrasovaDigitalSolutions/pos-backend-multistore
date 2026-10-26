<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductBatch extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'store_uid',
        'product_uid',
        'batch_number',
        'expired_date',
        'current_stock',
        'initial_stock',
        'buy_price',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'expired_date' => 'date',
            'current_stock' => 'float',
            'initial_stock' => 'float',
            'buy_price' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function saleItemBatches(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class, 'product_batch_uid', 'uid');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active')->where('current_stock', '>', 0);
    }

    public function scopeFefo($query)
    {
        return $query->orderBy('expired_date', 'asc');
    }
}
