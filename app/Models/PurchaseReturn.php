<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'store_uid',
        'nomor_retur',
        'stock_receiving_uid',
        'supplier_uid',
        'tanggal_retur',
        'total_nominal',
        'resolution_type',
        'catatan_penyelesaian',
        'catatan',
        'status',
        'user_uid',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'stock_receiving_uid' => 'string',
            'supplier_uid' => 'string',
            'tanggal_retur' => 'date',
            'total_nominal' => 'integer',
            'user_uid' => 'string',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class, 'purchase_return_uid', 'uid');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(PurchaseReturnSettlement::class, 'purchase_return_uid', 'uid');
    }

    public function stockReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'stock_receiving_uid', 'uid');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    protected static function booted()
    {
        static::updated(function (PurchaseReturn $return) {
            if ($return->isDirty('status') || $return->isDirty('total_nominal')) {
                if ($return->stock_receiving_uid) {
                    SupplierPayment::recalculateReceivingPayment($return->stock_receiving_uid);
                }
            }
        });

        static::deleted(function (PurchaseReturn $return) {
            if ($return->stock_receiving_uid) {
                SupplierPayment::recalculateReceivingPayment($return->stock_receiving_uid);
            }
        });
    }
}

