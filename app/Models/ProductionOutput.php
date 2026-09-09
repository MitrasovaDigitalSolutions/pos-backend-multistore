<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOutput extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'production_uid',
        'product_uid',
        'kuantitas',
        'hpp_satuan',
        'subtotal_hpp',
        'tipe_output',
        'harga_estimasi_jual',
        'biaya_tambahan_pisah',
        'alokasi_kain_kg',
        'update_harga_jual',
        'harga_jual_lama',
        'harga_jual_baru',
        'margin_baru',
    ];

    protected function casts(): array
    {
        return [
            'production_uid' => 'string',
            'product_uid' => 'string',
            'kuantitas' => 'float',
            'hpp_satuan' => 'integer',
            'subtotal_hpp' => 'integer',
            'tipe_output' => 'string',
            'harga_estimasi_jual' => 'integer',
            'biaya_tambahan_pisah' => 'integer',
            'alokasi_kain_kg' => 'float',
            'update_harga_jual' => 'boolean',
            'harga_jual_lama' => 'integer',
            'harga_jual_baru' => 'integer',
            'margin_baru' => 'float',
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
