<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'user_id',
        'member_id',
        'cash_drawer_session_id',
        'nomor_transaksi',
        'subtotal',
        'pajak',
        'diskon',
        'total',
        'metode_pembayaran',
        'nominal_bayar',
        'kembalian',
        'cash_amount',
        'card_amount',
        'jenis_kartu',
        'nomor_kartu_akhir',
        'referensi_edc',
        'status',
        'catatan_void',
        'void_by',
        'voided_at',
        'is_offline',
        'offline_id',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'pajak' => 'integer',
            'diskon' => 'integer',
            'total' => 'integer',
            'nominal_bayar' => 'integer',
            'kembalian' => 'integer',
            'cash_amount' => 'integer',
            'card_amount' => 'integer',
            'cash_drawer_session_id' => 'integer',
            'is_offline' => 'boolean',
            'voided_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted()
    {
        static::created(function (Sale $sale) {
            if ($sale->status !== 'void' && in_array($sale->metode_pembayaran, ['cash', 'split'])) {
                $cashAmount = $sale->metode_pembayaran === 'split' ? (int)$sale->cash_amount : (int)$sale->total;
                if ($cashAmount > 0) {
                    CashLedger::create([
                        'cash_account_id' => 1, // Kas Kasir
                        'amount' => $cashAmount,
                        'tipe' => 'inflow',
                        'kategori' => 'sales',
                        'sale_id' => $sale->id,
                        'cash_drawer_session_id' => $sale->cash_drawer_session_id,
                    ]);
                }
            }
        });

        static::updating(function (Sale $sale) {
            $oldStatus = $sale->getOriginal('status');
            $newStatus = $sale->status;

            if ($oldStatus !== 'void' && $newStatus === 'void') {
                // Remove the cash ledger entry to reverse account balance effect
                CashLedger::where('sale_id', $sale->id)->delete();
            }
        });

        static::deleted(function (Sale $sale) {
            CashLedger::where('sale_id', $sale->id)->delete();
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class);
    }

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
