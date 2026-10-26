<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrescriptionHistory extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'sale_uid',
        'prescription_uid',
        'nama_racikan',
        'jenis_racikan',
        'jumlah_kemasan',
        'aturan_pakai',
        'tuslah_fee',
        'embalase_fee',
        'total_harga',
    ];

    protected function casts(): array
    {
        return [
            'jumlah_kemasan' => 'integer',
            'tuslah_fee' => 'float',
            'embalase_fee' => 'float',
            'total_harga' => 'float',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_uid', 'uid');
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class, 'prescription_uid', 'uid');
    }

    public function ingredients(): HasMany
    {
        return $this->hasMany(PrescriptionHistoryIngredient::class, 'prescription_history_uid', 'uid');
    }
}
