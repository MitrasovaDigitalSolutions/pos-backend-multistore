<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Sale extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'uid',
        'store_uid',
        'user_uid',
        'member_uid',
        'cash_drawer_session_uid',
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
        'debt_amount'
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
            'debt_amount' => 'integer',
            'member_uid' => 'string',
            'cash_drawer_session_uid' => 'string',
            'user_uid' => 'string',
            'is_offline' => 'boolean',
            'voided_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted()
    {
        // Remove created observer completely since sale is created as draft

        static::updated(function (Sale $sale) {
            $oldStatus = $sale->getOriginal('status');
            $newStatus = $sale->status;

            // When a sale transitions from draft to completed
            if ($oldStatus === 'draft' && $newStatus === 'completed') {
                // Handle Cash Portion (Kas Kasir)
                if (in_array($sale->metode_pembayaran, ['cash', 'split'])) {
                    $cashAmount = $sale->metode_pembayaran === 'split' ? (int)$sale->cash_amount : (int)$sale->total;
                    if ($cashAmount > 0) {
                        CashLedger::create([
                            'cash_account_uid' => AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID),
                            'amount' => $cashAmount,
                            'tipe' => 'inflow',
                            'kategori' => 'sales',
                            'sale_uid' => $sale->uid,
                            'cash_drawer_session_uid' => $sale->cash_drawer_session_uid,
                        ]);
                    }
                }

                // Handle Card Portion (Saldo Bank)
                if (in_array($sale->metode_pembayaran, ['card', 'split'])) {
                    $cardAmount = $sale->metode_pembayaran === 'split' ? (int)$sale->card_amount : (int)$sale->total;
                    if ($cardAmount > 0) {
                        CashLedger::create([
                            'cash_account_uid' => AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_BANK_UID),
                            'amount' => $cardAmount,
                            'tipe' => 'inflow',
                            'kategori' => 'sales',
                            'sale_uid' => $sale->uid,
                            // Card payments do NOT go into the physical cash drawer session
                        ]);
                    }
                }

                // Handle Cash Down-Payment on a Debt sale (Kas Kasir).
                // The cash DP increases the drawer's expected_cash via recordCashDrawerSale,
                // so it must also enter the register account ledger to keep them in sync.
                if ($sale->metode_pembayaran === 'debt') {
                    $dpAmount = (int) $sale->total - (int) $sale->debt_amount;
                    if ($dpAmount > 0) {
                        CashLedger::create([
                            'cash_account_uid' => AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID),
                            'amount' => $dpAmount,
                            'tipe' => 'inflow',
                            'kategori' => 'sales',
                            'sale_uid' => $sale->uid,
                            'cash_drawer_session_uid' => $sale->cash_drawer_session_uid,
                        ]);
                    }
                }
            }

            // When a sale is voided
            if ($oldStatus !== 'void' && $newStatus === 'void') {
                // Remove the cash ledger entry to reverse account balance effect
                CashLedger::where('sale_uid', $sale->uid)->delete();
            }
        });

        static::deleted(function (Sale $sale) {
            CashLedger::where('sale_uid', $sale->uid)->delete();
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class, 'cash_drawer_session_uid', 'uid');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_uid', 'uid');
    }

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by_uid', 'uid');
    }
}
