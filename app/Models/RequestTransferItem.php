<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RequestTransferItem extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'request_transfer_uid',
        'product_uid',
        'store_uid',
        'kuantitas',
        'qty_dipesan',
        'qty_dikirim',
    ];

    protected function casts(): array
    {
        return [
            'request_transfer_uid' => 'string',
            'product_uid' => 'string',
            'store_uid' => 'string',
            'kuantitas' => 'float',
            'qty_dipesan' => 'float',
            'qty_dikirim' => 'float',
        ];
    }

    public function requestTransfer(): BelongsTo
    {
        return $this->belongsTo(RequestTransfer::class, 'request_transfer_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }
}
