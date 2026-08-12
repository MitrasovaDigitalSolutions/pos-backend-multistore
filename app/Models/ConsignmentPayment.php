<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConsignmentPayment extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    protected $fillable = [
        'store_uid',
        'user_uid',
        'nomor_pembayaran',
        'consignment_receiving_uid',
        'jumlah_bayar',
        'cash_account_uid',
        'metode_pembayaran',
        'tanggal_bayar',
        'catatan',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'user_uid' => 'string',
            'consignment_receiving_uid' => 'string',
            'jumlah_bayar' => 'integer',
            'cash_account_uid' => 'string',
            'tanggal_bayar' => 'date',
        ];
    }

    public function receiving(): BelongsTo
    {
        return $this->belongsTo(ConsignmentReceiving::class, 'consignment_receiving_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }
}
