<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplierSale extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'supplier_uid',
        'nama',
        'keterangan',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'supplier_uid' => 'string',
            'nama' => 'string',
            'keterangan' => 'string',
            'status' => 'string',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uid', 'uid');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SupplierSaleItem::class, 'supplier_sales_uid', 'uid');
    }
}
