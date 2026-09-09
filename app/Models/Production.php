<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Production extends Model
{
    use BelongsToStore;
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_uid',
        'nomor_produksi',
        'tanggal',
        'tanggal_mulai',
        'tanggal_selesai',
        'total_biaya_bahan',
        'total_biaya_tenaga_kerja',
        'total_biaya_overhead',
        'total_kredit_restan',
        'total_kredit_byproduct',
        'total_biaya_bersih',
        'metode_alokasi',
        'total_qty_output',
        'catatan',
        'status',
        'voided_at',
        'created_by_user',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'tanggal' => 'date:Y-m-d',
            'tanggal_mulai' => 'date:Y-m-d',
            'tanggal_selesai' => 'date:Y-m-d',
            'total_biaya_bahan' => 'integer',
            'total_biaya_tenaga_kerja' => 'integer',
            'total_biaya_overhead' => 'integer',
            'total_kredit_restan' => 'integer',
            'total_kredit_byproduct' => 'integer',
            'total_biaya_bersih' => 'integer',
            'metode_alokasi' => 'string',
            'total_qty_output' => 'float',
            'voided_at' => 'datetime',
            'created_by_user' => 'string',
        ];
    }

    public function additionalCosts(): HasMany
    {
        return $this->hasMany(ProductionAdditionalCost::class, 'production_uid', 'uid');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ProductionMaterial::class, 'production_uid', 'uid');
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(ProductionOutput::class, 'production_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user', 'uid');
    }
}
