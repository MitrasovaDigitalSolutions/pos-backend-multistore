<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class TransactionCoaMapping extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $table = 'transaction_coa_mappings';

    protected $primaryKey = 'uid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'transaction_type',
        'slot',
        'chart_of_account_uid',
    ];

    protected $casts = [
        'chart_of_account_uid' => 'string',
    ];

    public function coa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_uid', 'uid');
    }
}

