<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChartOfAccount extends Model
{
    use BelongsToStore;
    use HasUuids;
    use HasFactory;
    use BelongsToStore;

    protected $primaryKey = 'uid';

    protected $table = 'chart_of_accounts';

    protected $fillable = [
        'kode',
        'nama',
        'tipe',
        'saldo_normal',
        'parent_uid',
        'is_active',
        'keterangan',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'parent_uid' => 'string',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'parent_uid', 'uid');
    }

    public function children(): HasMany
    {
        return $this->hasMany(ChartOfAccount::class, 'parent_uid', 'uid');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(CashLedger::class, 'chart_of_account_uid', 'uid');
    }
}
