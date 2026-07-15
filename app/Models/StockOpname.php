<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpname extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'store_uid',
        'nomor_opname',
        'catatan',
        'status',
        'user_uid',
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
        return $this->hasMany(StockOpnameItem::class, 'stock_opname_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }
}

