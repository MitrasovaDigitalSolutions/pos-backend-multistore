<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReceivingItem extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'stock_receiving_uid',
        'product_uid',
        'kuantitas',
        'harga_beli',
        'update_harga_jual',
        'harga_jual_baru',
        'margin_baru',
        'batch_number',
        'expired_date',
    ];

    protected function casts(): array
    {
        return [
            'harga_beli' => 'integer',
            'kuantitas' => 'float',
            'harga_jual_baru' => 'integer',
            'margin_baru' => 'float',
            'expired_date' => 'date',
        ];
    }

    public function receiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'stock_receiving_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}

