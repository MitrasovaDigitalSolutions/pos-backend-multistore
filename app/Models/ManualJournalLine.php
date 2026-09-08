<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;

class ManualJournalLine extends Model
{
    use BelongsToStore;
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'manual_journal_uid',
        'chart_of_account_uid',
        'description',
        'debit',
        'credit'
    ];

    public function journal()
    {
        return $this->belongsTo(ManualJournal::class, 'manual_journal_uid', 'uid');
    }

    public function manualJournal()
    {
        return $this->journal();
    }

    public function account()
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_of_account_uid', 'uid');
    }
}

