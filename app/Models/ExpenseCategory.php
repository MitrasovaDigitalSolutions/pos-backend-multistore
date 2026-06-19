<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'nama',
        'keterangan',
        'is_recurring',
        'hari_jatuh_tempo',
    ];

    protected $casts = [
        'is_recurring' => 'boolean',
        'hari_jatuh_tempo' => 'integer',
    ];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'expense_category_id');
    }
}
