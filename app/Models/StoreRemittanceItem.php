<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreRemittanceItem extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_remittance_uid',
        'sale_item_uid',
        'nominal_pasok',
        'nominal_komisi',
    ];

    protected function casts(): array
    {
        return [
            'store_remittance_uid' => 'string',
            'sale_item_uid' => 'string',
            'nominal_pasok' => 'decimal:2',
            'nominal_komisi' => 'decimal:2',
        ];
    }

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(StoreRemittance::class, 'store_remittance_uid', 'uid');
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_uid', 'uid');
    }
}
