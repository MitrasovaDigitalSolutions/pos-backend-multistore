<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConsignmentReceivingItem extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    protected $fillable = [
        'consignment_receiving_uid',
        'product_uid',
        'kuantitas',
        'harga_beli',
        'qty_terjual',
        'qty_diretur',
        'update_harga_jual',
        'harga_jual_baru',
        'margin_baru',
    ];

    protected function casts(): array
    {
        return [
            'consignment_receiving_uid' => 'string',
            'product_uid' => 'string',
            'kuantitas' => 'float',
            'harga_beli' => 'integer',
            'qty_terjual' => 'float',
            'qty_diretur' => 'float',
            'harga_jual_baru' => 'integer',
            'margin_baru' => 'float',
        ];
    }

    public function getSisaAttribute(): float
    {
        return max(0, (float) $this->kuantitas - (float) $this->qty_terjual - (float) $this->qty_diretur);
    }

    public function receiving(): BelongsTo
    {
        return $this->belongsTo(ConsignmentReceiving::class, 'consignment_receiving_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}
