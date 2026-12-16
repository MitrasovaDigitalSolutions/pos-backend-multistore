<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionAdditionalCost extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'production_uid',
        'nama_biaya',
        'tipe_hitung',
        'tarif',
        'nominal',
    ];

    protected function casts(): array
    {
        return [
            'tipe_hitung' => 'string',
            'tarif' => 'integer',
            'nominal' => 'integer',
        ];
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class, 'production_uid', 'uid');
    }
}
