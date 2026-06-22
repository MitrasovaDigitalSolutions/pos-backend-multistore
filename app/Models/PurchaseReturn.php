<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'nomor_retur',
        'stock_receiving_id',
        'supplier_id',
        'tanggal_retur',
        'total_nominal',
        'resolution_type',
        'catatan_penyelesaian',
        'catatan',
        'status',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'stock_receiving_id' => 'integer',
            'supplier_id' => 'integer',
            'tanggal_retur' => 'date',
            'total_nominal' => 'integer',
            'user_id' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(PurchaseReturnSettlement::class);
    }

    public function stockReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted()
    {
        static::updated(function (PurchaseReturn $return) {
            if ($return->isDirty('status') || $return->isDirty('total_nominal')) {
                if ($return->stock_receiving_id) {
                    SupplierPayment::recalculateReceivingPayment($return->stock_receiving_id);
                }
            }
        });

        static::deleted(function (PurchaseReturn $return) {
            if ($return->stock_receiving_id) {
                SupplierPayment::recalculateReceivingPayment($return->stock_receiving_id);
            }
        });
    }
}
