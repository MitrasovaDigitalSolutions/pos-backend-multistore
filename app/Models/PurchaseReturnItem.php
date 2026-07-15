<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnItem extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'purchase_return_uid',
        'product_uid',
        'kuantitas',
        'harga_beli',
        'alasan',
    ];

    protected function casts(): array
    {
        return [
            'purchase_return_uid' => 'string',
            'product_uid' => 'string',
            'kuantitas' => 'float',
            'harga_beli' => 'integer',
        ];
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'purchase_return_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}

