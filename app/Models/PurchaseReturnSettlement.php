<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnSettlement extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'store_uid',
        'purchase_return_uid',
        'resolution_type',
        'amount',
        'cash_account_uid',
        'target_receiving_uid',
        'nomor_transaksi',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'purchase_return_uid' => 'string',
            'amount' => 'integer',
            'cash_account_uid' => 'string',
            'target_receiving_uid' => 'string',
        ];
    }

    protected static function booted()
    {
        static::created(function (PurchaseReturnSettlement $settlement) {
            if ($settlement->status !== 'void') {
                if ($settlement->resolution_type === 'refund' && $settlement->cash_account_uid) {
                    CashLedger::create([
                        'cash_account_uid' => $settlement->cash_account_uid,
                        'amount' => $settlement->amount,
                        'tipe' => 'inflow',
                        'kategori' => 'purchase_return_refund',
                        'purchase_return_settlement_uid' => $settlement->uid,
                    ]);
                }

                $receivingUid = $settlement->target_receiving_uid ?: ($settlement->purchaseReturn?->stock_receiving_uid ?? null);
                if ($receivingUid) {
                    SupplierPayment::recalculateReceivingPayment($receivingUid);
                }
            }
        });

        static::updating(function (PurchaseReturnSettlement $settlement) {
            $oldStatus = $settlement->getOriginal('status');
            $newStatus = $settlement->status;

            if ($oldStatus !== 'void' && $newStatus === 'void') {
                CashLedger::where('purchase_return_settlement_uid', $settlement->uid)->delete();
                $receivingUid = $settlement->target_receiving_uid ?: ($settlement->purchaseReturn?->stock_receiving_uid ?? null);
                if ($receivingUid) {
                    SupplierPayment::recalculateReceivingPayment($receivingUid);
                }
            }
        });

        static::deleted(function (PurchaseReturnSettlement $settlement) {
            CashLedger::where('purchase_return_settlement_uid', $settlement->uid)->delete();
            $receivingUid = $settlement->target_receiving_uid ?: ($settlement->purchaseReturn?->stock_receiving_uid ?? null);
            if ($receivingUid) {
                SupplierPayment::recalculateReceivingPayment($receivingUid);
            }
        });
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'purchase_return_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function targetReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'target_receiving_uid', 'uid');
    }
}

