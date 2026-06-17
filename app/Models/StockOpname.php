<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpname extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'nomor_opname',
        'catatan',
        'status',
        'user_id',
        'completed_at',
        'total_items',
        'processed_items',
        'progress',
        'error_message',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
        'total_items' => 'integer',
        'processed_items' => 'integer',
        'progress' => 'integer',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
