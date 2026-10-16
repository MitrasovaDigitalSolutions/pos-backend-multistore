<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashLedger extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    protected $table = 'cash_ledger';

    protected $fillable = [
        'store_uid',
        'cash_account_uid',
        'amount',
        'tipe',
        'kategori',
        'sale_uid',
        'member_payment_uid',
        'supplier_payment_uid',
        'consignment_payment_uid',
        'store_remittance_uid',
        'purchase_return_settlement_uid',
        'stock_receiving_uid',
        'cash_drawer_session_uid',
        'cash_drawer_movement_uid',
        'expense_uid',
        'asset_uid',
        'chart_of_account_uid',
        'user_uid',
    ];

    protected function casts(): array
    {
        return [
            'cash_account_uid' => 'string',
            'amount' => 'integer',
            'sale_uid' => 'string',
            'member_payment_uid' => 'string',
            'supplier_payment_uid' => 'string',
            'consignment_payment_uid' => 'string',
            'store_remittance_uid' => 'string',
            'purchase_return_settlement_uid' => 'string',
            'stock_receiving_uid' => 'string',
            'cash_drawer_session_uid' => 'string',
            'cash_drawer_movement_uid' => 'string',
            'expense_uid' => 'string',
            'asset_uid' => 'string',
            'user_uid' => 'string',
        ];
    }

    protected static function booted()
    {
        static::creating(function (CashLedger $ledger) {
            if (empty($ledger->user_uid) && auth()->check()) {
                $ledger->user_uid = auth()->id();
            }
        });

        static::created(function (CashLedger $ledger) {
            CashAccount::where('uid', $ledger->cash_account_uid)->increment('saldo', $ledger->amount);
        });

        static::updating(function (CashLedger $ledger) {
            $oldAmount = $ledger->getOriginal('amount');
            $oldAccountId = $ledger->getOriginal('cash_account_uid');
            $newAmount = $ledger->amount;
            $newAccountId = $ledger->cash_account_uid;

            if ($oldAccountId === $newAccountId) {
                $diff = $newAmount - $oldAmount;
                if ($diff !== 0) {
                    CashAccount::where('uid', $newAccountId)->increment('saldo', $diff);
                }
            } else {
                // Reverse old account effect
                CashAccount::where('uid', $oldAccountId)->decrement('saldo', $oldAmount);
                // Apply new account effect
                CashAccount::where('uid', $newAccountId)->increment('saldo', $newAmount);
            }
        });

        static::deleted(function (CashLedger $ledger) {
            CashAccount::where('uid', $ledger->cash_account_uid)->decrement('saldo', $ledger->amount);
        });
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_uid', 'uid');
    }

    public function supplierPayment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_uid', 'uid');
    }

    public function consignmentPayment(): BelongsTo
    {
        return $this->belongsTo(ConsignmentPayment::class, 'consignment_payment_uid', 'uid');
    }

    public function storeRemittance(): BelongsTo
    {
        return $this->belongsTo(StoreRemittance::class, 'store_remittance_uid', 'uid');
    }

    public function purchaseReturnSettlement(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturnSettlement::class, 'purchase_return_settlement_uid', 'uid');
    }

    public function stockReceiving(): BelongsTo
    {
        return $this->belongsTo(StockReceiving::class, 'stock_receiving_uid', 'uid');
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class, 'cash_drawer_session_uid', 'uid');
    }

    public function cashDrawerMovement(): BelongsTo
    {
        return $this->belongsTo(CashDrawerMovement::class, 'cash_drawer_movement_uid', 'uid');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_uid', 'uid');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_uid', 'uid');
    }

    public function memberPayment(): BelongsTo
    {
        return $this->belongsTo(MemberPayment::class, 'member_payment_uid', 'uid');
    }

    public function chartOfAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }
}

