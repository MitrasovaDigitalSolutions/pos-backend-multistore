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
        'store_uid',
        'nama_racikan',
        'jenis_racikan',
        'aturan_pakai',
        'tuslah_fee',
        'embalase_fee',
    ];

    protected function casts(): array
    {
        return [
            'tuslah_fee' => 'float',
            'embalase_fee' => 'float',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(PrescriptionIngredient::class, 'prescription_uid', 'uid');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(PrescriptionHistory::class, 'prescription_uid', 'uid');
    }
}
