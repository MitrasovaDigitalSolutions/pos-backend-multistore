<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class StockTransfer extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_uid_source',
        'store_uid_destination',
        'nomor_transfer',
        'status',
        'user_uid_source',
        'user_uid_destination',
        'catatan',
        'tanggal_kirim',
        'tanggal_terima',
        'perlu_review',
        'direview_at',
    ];

    protected $casts = [
        'tanggal_kirim' => 'datetime',
        'tanggal_terima' => 'datetime',
        'perlu_review' => 'boolean',
        'direview_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class, 'stock_transfer_uid', 'uid');
    }

    public function sourceStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid_source', 'uid');
    }

    public function destinationStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid_destination', 'uid');
    }

    public function sourceUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid_source', 'uid');
    }

    public function destinationUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid_destination', 'uid');
    }

    /**
     * Scope: transfers visible to a given store (either as source or destination).
     * When storeUid is null (multistore disabled), returns all.
     */
    public function scopeVisibleToStore(Builder $query, ?string $storeUid): Builder
    {
        if ($storeUid === null) {
            return $query;
        }

        return $query->where('store_uid_source', $storeUid)
            ->orWhere('store_uid_destination', $storeUid);
    }
}