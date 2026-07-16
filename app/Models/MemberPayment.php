<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class MemberPayment extends Model
{
    use BelongsToStore;
    use HasUuids;
    use HasFactory;
    use BelongsToStore;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_uid',
        'member_uid',
        'user_uid',
        'cash_account_uid',
        'cash_drawer_session_uid',
        'cash_drawer_movement_uid',
        'nomor_pembayaran',
        'jumlah_bayar',
        'metode_pembayaran',
        'cash_received',
        'kembalian',
        'jenis_kartu',
        'nomor_kartu_akhir',
        'referensi_edc',
        'hutang_sebelum',
        'hutang_sesudah',
        'tanggal_bayar',
        'catatan',
        'status',
        'catatan_void',
        'void_by_uid',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'member_uid' => 'string',
            'user_uid' => 'string',
            'cash_account_uid' => 'string',
            'cash_drawer_session_uid' => 'string',
            'cash_drawer_movement_uid' => 'string',
            'jumlah_bayar' => 'integer',
            'cash_received' => 'integer',
            'kembalian' => 'integer',
            'hutang_sebelum' => 'integer',
            'hutang_sesudah' => 'integer',
            'tanggal_bayar' => 'date',
            'void_by_uid' => 'string',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * Generate a unique payment number.
     */
    public static function generateNomor(): string
    {
        do {
            $number = 'TRX-DEBT-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (self::withoutGlobalScopes()->where('nomor_pembayaran', $number)->exists());

        return $number;
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class, 'cash_drawer_session_uid', 'uid');
    }

    public function cashDrawerMovement(): BelongsTo
    {
        return $this->belongsTo(CashDrawerMovement::class, 'cash_drawer_movement_uid', 'uid');
    }

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by_uid', 'uid');
    }
}

