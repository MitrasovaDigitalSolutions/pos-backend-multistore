<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashLedger extends Model
{
    use HasFactory;

    protected $table = 'cash_ledger';

    protected $fillable = [
        'cash_account_id',
        'amount',
        'tipe',
        'kategori',
        'sale_id',
        'supplier_payment_id',
        'purchase_return_settlement_id',
        'stock_receiving_id',
        'cash_drawer_session_id',
        'cash_drawer_movement_id',
        'expense_id',
    ];

    protected function casts(): array
    {
        return [
            'cash_account_id' => 'integer',
            'amount' => 'integer',
            'sale_id' => 'integer',
            'supplier_payment_id' => 'integer',
            'purchase_return_settlement_id' => 'integer',
            'stock_receiving_id' => 'integer',
            'cash_drawer_session_id' => 'integer',
            'cash_drawer_movement_id' => 'integer',
            'expense_id' => 'integer',
        ];
    }

    protected static function booted()
    {
        static::created(function (CashLedger $ledger) {
            CashAccount::where('id', $ledger->cash_account_id)->increment('saldo', $ledger->amount);
        });

        static::updating(function (CashLedger $ledger) {
            $oldAmount = $ledger->getOriginal('amount');
            $oldAccountId = $ledger->getOriginal('cash_account_id');
            $newAmount = $ledger->amount;
            $newAccountId = $ledger->cash_account_id;

            if ($oldAccountId === $newAccountId) {
                $diff = $newAmount - $oldAmount;
                if ($diff !== 0) {
                    CashAccount::where('id', $newAccountId)->increment('saldo', $diff);
                }
            } else {
                // Reverse old account effect
                CashAccount::where('id', $oldAccountId)->decrement('saldo', $oldAmount);
                // Apply new account effect
                CashAccount::where('id', $newAccountId)->increment('saldo', $newAmount);
            }
        });

        static::deleted(function (CashLedger $ledger) {
            CashAccount::where('id', $ledger->cash_account_id)->decrement('saldo', $ledger->amount);
        });
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function supplierPayment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class);
    }

    public function purchaseReturnSettlement(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturnSettlement::class);
    }

    public function stockReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class);
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class);
    }

    public function cashDrawerMovement(): BelongsTo
    {
        return $this->belongsTo(CashDrawerMovement::class);
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
