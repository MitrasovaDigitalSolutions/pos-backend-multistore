<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Prescription extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'sale_uid',
        'store_uid',
        'doctor_name',
        'doctor_sip',
        'patient_name',
        'patient_age',
        'patient_address',
        'prescription_date',
        'notes',
        'tuslah_fee',
        'embalase_fee',
    ];

    protected function casts(): array
    {
        return [
            'prescription_date' => 'date',
            'tuslah_fee' => 'float',
            'embalase_fee' => 'float',
            'patient_age' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function compoundedItems(): HasMany
    {
        return $this->hasMany(CompoundedItem::class, 'prescription_uid', 'uid');
    }
}
