<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Expense extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'nomor_pengeluaran',
        'nama',
        'expense_category_uid',
        'cash_account_uid',
        'amount',
        'catatan',
        'tanggal',
        'user_uid',
    ];

    protected $casts = [
        'amount' => 'integer',
        'tanggal' => 'date',
        'expense_category_uid' => 'string',
        'cash_account_uid' => 'string',
        'user_uid' => 'string',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function ledger(): HasOne
    {
        return $this->hasOne(CashLedger::class, 'expense_uid', 'uid');
    }

    protected static function booted()
    {
        static::creating(function (Expense $expense) {
            if (empty($expense->nomor_pengeluaran)) {
                $expense->nomor_pengeluaran = 'EXP-' . Carbon::parse($expense->tanggal)->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            }

            if (empty($expense->nama)) {
                $category = $expense->category ?: ExpenseCategory::find($expense->expense_category_uid);
                $categoryName = $category ? $category->nama : 'Pengeluaran';
                $datePrefix = Carbon::parse($expense->tanggal)->format('dmy');
                $expense->nama = "{$datePrefix}#{$categoryName}";
            }

            if (empty($expense->user_uid) && auth()->check()) {
                $expense->user_uid = auth()->id();
            }
        });

        static::created(function (Expense $expense) {
            $expense->ledger()->create([
                'cash_account_uid' => $expense->cash_account_uid,
                'amount' => -$expense->amount, // Credit outflow (negative)
                'tipe' => 'credit',
                'kategori' => 'expense',
            ]);
        });

        static::updating(function (Expense $expense) {
            if ($expense->isDirty(['cash_account_uid', 'amount'])) {
                $ledger = $expense->ledger;
                if ($ledger) {
                    $ledger->update([
                        'cash_account_uid' => $expense->cash_account_uid,
                        'amount' => -$expense->amount,
                    ]);
                }
            }
        });

        static::deleting(function (Expense $expense) {
            $ledger = $expense->ledger;
            if ($ledger) {
                $ledger->delete();
            }
        });
    }
}

