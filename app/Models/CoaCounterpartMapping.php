<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class CoaCounterpartMapping extends Model
{
    use HasUuids;

    protected $table = 'coa_counterpart_mappings';

    protected $primaryKey = 'uid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'coa_uid',
        'counterpart_coa_uid',
        'keterangan',
    ];

    protected $casts = [
        'coa_uid' => 'string',
        'counterpart_coa_uid' => 'string',
    ];

    public function coa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_uid', 'uid');
    }

    public function counterpart(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'counterpart_coa_uid', 'uid');
    }
}
