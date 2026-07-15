<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderItem extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'purchase_order_uid',
        'product_uid',
        'kuantitas',
        'kuantitas_diterima',
        'harga_estimasi',
    ];

    protected function casts(): array
    {
        return [
            'purchase_order_uid' => 'string',
            'product_uid' => 'string',
            'kuantitas' => 'float',
            'kuantitas_diterima' => 'float',
            'harga_estimasi' => 'integer',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}

