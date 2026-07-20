<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeneralLedger extends Model
{
    use BelongsToStore;
    use HasUuids;
    use HasFactory;
    use BelongsToStore;

    protected $primaryKey = 'uid';

    protected $table = 'general_ledger';

    protected $fillable = [
        'chart_of_account_uid',
        'transaction_coa_mapping_uid',
        'balance_reference_uid',
        'transaction_date',
        'debit',
        'credit',
        'reference_type',
        'reference_uid',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'transaction_date' => 'date',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_uid', 'uid');
    }

    public function balanceReference(): BelongsTo
    {
        return $this->belongsTo(self::class, 'balance_reference_uid', 'uid');
    }
}

