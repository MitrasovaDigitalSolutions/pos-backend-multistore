<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;

class ManualJournal extends Model
{
    use BelongsToStore;
    use HasFactory, HasUuids;
    use BelongsToStore;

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

    // ponytail: transaction_date is datetime so Buku Besar sorts intra-day by real time.
    // The reference number (MJ-YYYYMMDD-NNNN) uses the date part only — see ManualJournalController.
    protected function casts(): array
    {
        return ['transaction_date' => 'datetime'];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'uid');
    }
}

