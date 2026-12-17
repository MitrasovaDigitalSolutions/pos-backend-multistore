<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionAdditionalCost extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'production_uid',
        'expense_category_uid',
        'expense_uid',
        'nama_biaya',
        'tipe_hitung',
        'tarif',
        'nominal',
    ];

    protected function casts(): array
    {
        return [
            'expense_category_uid' => 'string',
            'expense_uid' => 'string',
            'tipe_hitung' => 'string',
            'tarif' => 'integer',
            'nominal' => 'integer',
        ];
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class, 'production_uid', 'uid');
    }

    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_uid', 'uid');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_uid', 'uid');
    }
}
