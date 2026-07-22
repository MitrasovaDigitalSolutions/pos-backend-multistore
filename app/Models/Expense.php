<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use App\Models\CashLedger;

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
        'status',
        'catatan_void',
        'void_by_uid',
        'voided_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'tanggal' => 'date',
        'expense_category_uid' => 'string',
        'cash_account_uid' => 'string',
        'user_uid' => 'string',
        'status' => 'string',
        'void_by_uid' => 'string',
        'voided_at' => 'datetime',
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

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by_uid', 'uid');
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
            CashLedger::create([
                'cash_account_uid' => $expense->cash_account_uid,
                'amount' => -$expense->amount, // Credit outflow (negative)
                'tipe' => 'credit',
                'kategori' => 'expense',
                'expense_uid' => $expense->uid,
            ]);
        });

        static::updating(function (Expense $expense) {
            $oldStatus = $expense->getOriginal('status');
            if ($oldStatus !== 'void' && $expense->status === 'void') {
                // ponytail: expense void = create reversal CashLedger for GL entry
                CashLedger::create([
                    'cash_account_uid' => $expense->cash_account_uid,
                    'amount' => $expense->amount,
                    'tipe' => 'inflow',
                    'kategori' => 'expense_void',
                    'expense_uid' => $expense->uid,
                ]);
                return;
            }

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

        // ponytail: expense soft delete
        // no deleting hook needed since it's soft voided now. Keep deleted hook just in case hard delete happens.
        static::deleting(function (Expense $expense) {
            CashLedger::where('expense_uid', $expense->uid)->get()->each->delete();
        });
    }
}

