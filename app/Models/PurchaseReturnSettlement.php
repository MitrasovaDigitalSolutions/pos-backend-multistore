<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnSettlement extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'purchase_return_id',
        'resolution_type',
        'amount',
        'cash_account_id',
        'target_receiving_id',
        'nomor_transaksi',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'purchase_return_id' => 'integer',
            'amount' => 'integer',
            'cash_account_id' => 'integer',
            'target_receiving_id' => 'integer',
        ];
    }

    protected static function booted()
    {
        static::created(function (PurchaseReturnSettlement $settlement) {
            if ($settlement->status !== 'void') {
                if ($settlement->resolution_type === 'refund' && $settlement->cash_account_id) {
                    CashLedger::create([
                        'cash_account_id' => $settlement->cash_account_id,
                        'amount' => $settlement->amount,
                        'tipe' => 'inflow',
                        'kategori' => 'purchase_return_refund',
                        'purchase_return_settlement_id' => $settlement->id,
                    ]);
                }

                $receivingId = $settlement->target_receiving_id ?: ($settlement->purchaseReturn?->stock_receiving_id ?? null);
                if ($receivingId) {
                    SupplierPayment::recalculateReceivingPayment($receivingId);
                }
            }
        });

        static::updating(function (PurchaseReturnSettlement $settlement) {
            $oldStatus = $settlement->getOriginal('status');
            $newStatus = $settlement->status;

            if ($oldStatus !== 'void' && $newStatus === 'void') {
                CashLedger::where('purchase_return_settlement_id', $settlement->id)->delete();
                $receivingId = $settlement->target_receiving_id ?: ($settlement->purchaseReturn?->stock_receiving_id ?? null);
                if ($receivingId) {
                    SupplierPayment::recalculateReceivingPayment($receivingId);
                }
            }
        });

        static::deleted(function (PurchaseReturnSettlement $settlement) {
            CashLedger::where('purchase_return_settlement_id', $settlement->id)->delete();
            $receivingId = $settlement->target_receiving_id ?: ($settlement->purchaseReturn?->stock_receiving_id ?? null);
            if ($receivingId) {
                SupplierPayment::recalculateReceivingPayment($receivingId);
            }
        });
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function targetReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'target_receiving_id');
    }
}
