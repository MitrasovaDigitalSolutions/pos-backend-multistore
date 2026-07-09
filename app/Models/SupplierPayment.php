<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Models\AppSetting;
use App\Models\CashDrawerSession;
use App\Models\CashDrawerMovement;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPayment extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    protected $fillable = [
        'store_uid',
        'stock_receiving_uid',
        'user_uid',
        'nomor_pembayaran',
        'jumlah_bayar',
        'metode_pembayaran',
        'cash_account_uid',
        'tanggal_bayar',
        'catatan',
        'status',
        'catatan_void',
        'void_by_uid',
        'voided_at',
    ];

    protected $appends = [
        'total',
        'nomor_transaksi',
        'referensi_uid',
        'referensi_tipe',
        'tipe',
        'kategori'
    ];

    public function getTotalAttribute(): int
    {
        return (int) ($this->attributes['jumlah_bayar'] ?? 0);
    }

    public function setTotalAttribute($value): void
    {
        $this->attributes['jumlah_bayar'] = $value;
    }

    public function getNomorTransaksiAttribute(): ?string
    {
        return $this->attributes['nomor_pembayaran'] ?? null;
    }

    public function setNomorTransaksiAttribute($value): void
    {
        $this->attributes['nomor_pembayaran'] = $value;
    }

    public function getReferensiUidAttribute(): ?string
    {
        return $this->attributes['stock_receiving_uid'] ?? null;
    }

    public function getReferensiTipeAttribute(): string
    {
        return 'receiving';
    }

    public function getTipeAttribute(): string
    {
        return 'supplier_payment';
    }

    public function getKategoriAttribute(): string
    {
        return 'pembelian_supplier';
    }

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'stock_receiving_uid' => 'string',
            'user_uid' => 'string',
            'jumlah_bayar' => 'integer',
            'cash_account_uid' => 'string',
            'tanggal_bayar' => 'date',
            'void_by_uid' => 'string',
            'voided_at' => 'datetime',
        ];
    }

    protected static function booted()
    {
        static::created(function (SupplierPayment $payment) {
            if ($payment->status !== 'void') {
                $sessionUid = null;
                $registerAccountUid = null;
                try {
                    $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                } catch (\Exception $e) {}
                
                $isRegisterAccount = $registerAccountUid && $payment->cash_account_uid === $registerAccountUid;
                
                if ($isRegisterAccount) {
                    $activeSession = CashDrawerSession::where('user_uid', $payment->user_uid)
                        ->where('status', 'open')
                        ->first();
                        
                    if ($activeSession) {
                        $sessionUid = $activeSession->uid;
                        CashDrawerMovement::create([
                            'cash_drawer_session_uid' => $activeSession->uid,
                            'type' => 'cash_out',
                            'amount' => $payment->jumlah_bayar,
                            'balance_before' => $activeSession->expected_cash,
                            'balance_after' => $activeSession->expected_cash - $payment->jumlah_bayar,
                            'note' => 'Pembayaran supplier ' . $payment->nomor_pembayaran,
                            'user_uid' => $payment->user_uid,
                        ]);
                        $activeSession->decrement('expected_cash', $payment->jumlah_bayar);
                        $activeSession->increment('cash_out_total', $payment->jumlah_bayar);
                    } else {
                        // No open cash drawer session for this user → fallback to Kas Utama
                        // so the register account does not go negative without a drawer record.
                        $mainAccountUid = null;
                        try {
                            $mainAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
                        } catch (\Exception $e) {}
                        if ($mainAccountUid) {
                            $payment->cash_account_uid = $mainAccountUid;
                        }
                    }
                }

                CashLedger::create([
                    'cash_account_uid' => $payment->cash_account_uid,
                    'amount' => -$payment->jumlah_bayar,
                    'tipe' => 'outflow',
                    'kategori' => 'supplier_payment',
                    'supplier_payment_uid' => $payment->uid,
                    'stock_receiving_uid' => $payment->stock_receiving_uid,
                    'cash_drawer_session_uid' => $sessionUid,
                ]);
            }
            self::recalculateReceivingPayment($payment->stock_receiving_uid);
        });

        static::updating(function (SupplierPayment $payment) {
            $oldStatus = $payment->getOriginal('status');
            $newStatus = $payment->status;

            if ($oldStatus !== 'void' && $newStatus === 'void') {
                $registerAccountUid = null;
                $mainAccountUid = null;
                try {
                    $registerAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                    $mainAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
                } catch (\Exception $e) {}
                
                $isRegisterAccount = $registerAccountUid && $payment->cash_account_uid === $registerAccountUid;
                $targetAccountUid = $payment->cash_account_uid;

                if ($isRegisterAccount) {
                    $originalLedger = CashLedger::where('supplier_payment_uid', $payment->uid)->first();
                    $originalSession = $originalLedger && $originalLedger->cash_drawer_session_uid 
                        ? CashDrawerSession::find($originalLedger->cash_drawer_session_uid) 
                        : null;

                    if ($originalSession && $originalSession->status === 'closed') {
                        $targetAccountUid = $mainAccountUid ?? $payment->cash_account_uid;
                    } elseif ($originalSession && $originalSession->status === 'open') {
                        CashDrawerMovement::create([
                            'cash_drawer_session_uid' => $originalSession->uid,
                            'type' => 'cash_in',
                            'amount' => $payment->jumlah_bayar,
                            'balance_before' => $originalSession->expected_cash,
                            'balance_after' => $originalSession->expected_cash + $payment->jumlah_bayar,
                            'note' => 'Pembatalan pembayaran supplier ' . $payment->nomor_pembayaran,
                            'user_uid' => $payment->void_by_uid ?? $payment->user_uid,
                        ]);
                        $originalSession->increment('expected_cash', $payment->jumlah_bayar);
                        $originalSession->decrement('cash_out_total', $payment->jumlah_bayar);
                    }
                }

                // Insert reversing entry (positive amount to offset the negative outflow)
                CashLedger::create([
                    'cash_account_uid' => $targetAccountUid,
                    'amount' => $payment->jumlah_bayar,
                    'tipe' => 'inflow',
                    'kategori' => 'supplier_payment_void',
                    'supplier_payment_uid' => $payment->uid,
                    'stock_receiving_uid' => $payment->stock_receiving_uid,
                ]);
            } elseif ($newStatus !== 'void') {
                // If not void, update existing ledger entries if amount or account changed
                $ledger = CashLedger::where('supplier_payment_uid', $payment->uid)
                    ->where('kategori', 'supplier_payment')
                    ->first();

                if ($ledger) {
                    $ledger->update([
                        'cash_account_uid' => $payment->cash_account_uid,
                        'amount' => -$payment->jumlah_bayar,
                    ]);
                }
            }
        });

        static::updated(function (SupplierPayment $payment) {
            self::recalculateReceivingPayment($payment->stock_receiving_uid);
        });

        static::deleted(function (SupplierPayment $payment) {
            CashLedger::where('supplier_payment_uid', $payment->uid)->delete();
            self::recalculateReceivingPayment($payment->stock_receiving_uid);
        });
    }

    public static function recalculateReceivingPayment(string $receivingId): void
    {
        $receiving = StockReceiving::find($receivingId);
        if (!$receiving) {
            return;
        }

        $totalPaid = self::where('stock_receiving_uid', $receivingId)
            ->where('status', '!=', 'void')
            ->sum('jumlah_bayar');

        $totalReturns = PurchaseReturn::where('stock_receiving_uid', $receivingId)
            ->where('status', 'completed')
            ->sum('total_nominal');

        $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receivingId) {
            $q->where('stock_receiving_uid', $receivingId);
        })
            ->where('resolution_type', 'refund')
            ->where('status', '!=', 'void')
            ->sum('amount');

        $totalEffectivePaid = $totalPaid + $totalReturns - $totalRefunds;
        $nilaiFaktur = $receiving->nilai_faktur ?? 0;

        if ($totalEffectivePaid <= 0) {
            $receiving->status_pembayaran = 'unpaid';
        } elseif ($totalEffectivePaid >= $nilaiFaktur) {
            $receiving->status_pembayaran = 'paid';
        } else {
            $receiving->status_pembayaran = 'partial';
        }

        $receiving->saveQuietly();
    }

    public function stockReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'stock_receiving_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by_uid', 'uid');
    }
}
