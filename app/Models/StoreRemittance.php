<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreRemittance extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'nomor_remittance',
        'store_uid',
        'store_uid_dest',
        'user_uid',
        'cash_account_source_uid',
        'cash_account_dest_uid',
        'total_omzet',
        'total_fee_komisi',
        'total_wajib_setor',
        'nominal_disetor',
        'bukti_transfer_url',
        'status',
        'catatan',
        'alasan_penolakan',
        'verified_by',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'store_uid_dest' => 'string',
            'user_uid' => 'string',
            'cash_account_source_uid' => 'string',
            'cash_account_dest_uid' => 'string',
            'total_omzet' => 'decimal:2',
            'total_fee_komisi' => 'decimal:2',
            'total_wajib_setor' => 'decimal:2',
            'nominal_disetor' => 'decimal:2',
            'verified_by' => 'string',
            'verified_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function destinationStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid_dest', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by', 'uid');
    }

    public function sourceCashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_source_uid', 'uid');
    }

    public function destinationCashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_dest_uid', 'uid');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StoreRemittanceItem::class, 'store_remittance_uid', 'uid');
    }
}
