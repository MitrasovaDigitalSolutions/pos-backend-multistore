<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Expense extends Model
{
    use HasFactory;

    protected $fillable = [
        'nomor_pengeluaran',
        'nama',
        'expense_category_id',
        'cash_account_id',
        'amount',
        'catatan',
        'tanggal',
        'user_id',
    ];

    protected $casts = [
        'amount' => 'integer',
        'tanggal' => 'date',
        'expense_category_id' => 'integer',
        'cash_account_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ledger(): HasOne
    {
        return $this->hasOne(CashLedger::class);
    }

    protected static function booted()
    {
        static::creating(function (Expense $expense) {
            if (empty($expense->nomor_pengeluaran)) {
                $expense->nomor_pengeluaran = 'EXP-' . Carbon::parse($expense->tanggal)->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            }

            if (empty($expense->nama)) {
                $category = $expense->category ?: ExpenseCategory::find($expense->expense_category_id);
                $categoryName = $category ? $category->nama : 'Pengeluaran';
                $datePrefix = Carbon::parse($expense->tanggal)->format('dmy');
                $expense->nama = "{$datePrefix}#{$categoryName}";
            }

            if (empty($expense->user_id) && auth()->check()) {
                $expense->user_id = auth()->id();
            }
        });

        static::created(function (Expense $expense) {
            $expense->ledger()->create([
                'cash_account_id' => $expense->cash_account_id,
                'amount' => -$expense->amount, // Credit outflow (negative)
                'tipe' => 'credit',
                'kategori' => 'expense',
            ]);
        });

        static::updating(function (Expense $expense) {
            if ($expense->isDirty(['cash_account_id', 'amount'])) {
                $ledger = $expense->ledger;
                if ($ledger) {
                    $ledger->update([
                        'cash_account_id' => $expense->cash_account_id,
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
