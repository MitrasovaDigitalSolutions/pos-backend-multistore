<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ManualJournal extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'transaction_date',
        'reference_number',
        'description',
        'status',
        'created_by'
    ];

    public function lines()
    {
        return $this->hasMany(ManualJournalLine::class, 'manual_journal_uid', 'uid');
    }

    // ponytail: normalize transaction_date to a date so the reference number is MJ-20260710-0001
    // (not MJ-20260710T08:45:39.025Z-0001) and whereDate() lookups match.
    protected function casts(): array
    {
        return ['transaction_date' => 'date'];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'uid');
    }
}
