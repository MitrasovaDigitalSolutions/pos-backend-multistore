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
        'reject_kuantitas',
        'hpp_satuan',
        'subtotal_hpp',
        'nilai_reject',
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
            'reject_kuantitas' => 'float',
            'hpp_satuan' => 'integer',
            'subtotal_hpp' => 'integer',
            'nilai_reject' => 'integer',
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
