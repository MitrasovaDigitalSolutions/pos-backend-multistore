<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionMaterial extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'production_uid',
        'product_uid',
        'kuantitas',
        'harga_satuan',
        'subtotal',
        'keterangan',
    ];

    protected function casts(): array
    {
        return [
            'production_uid' => 'string',
            'product_uid' => 'string',
            'kuantitas' => 'float',
            'harga_satuan' => 'integer',
            'subtotal' => 'integer',
            'keterangan' => 'string',
        ];
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class, 'production_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}
