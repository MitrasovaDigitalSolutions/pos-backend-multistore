<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RequestTransfer extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'nomor_request',
        'supplier_uid',
        'supplier_sales_uid',
        'request_by',
        'request_to',
        'user_uid',
        'status',
        'catatan',
        'tanggal_request',
    ];

    protected function casts(): array
    {
        return [
            'supplier_uid' => 'string',
            'supplier_sales_uid' => 'string',
            'request_by' => 'string',
            'request_to' => 'string',
            'user_uid' => 'string',
            'status' => 'string',
            'catatan' => 'string',
            'tanggal_request' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uid', 'uid');
    }

    public function supplierSale(): BelongsTo
    {
        return $this->belongsTo(SupplierSale::class, 'supplier_sales_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'request_by', 'uid');
    }

    public function requestedTo(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'request_to', 'uid');
    }

    public function items(): HasMany
    {
        return $this->hasMany(RequestTransferItem::class, 'request_transfer_uid', 'uid');
    }
}
