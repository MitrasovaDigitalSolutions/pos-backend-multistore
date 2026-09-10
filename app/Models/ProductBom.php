<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductBom extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'product_uid',
        'material_product_uid',
        'component_type_uid',
        'kuantitas_standar',
        'tipe_komponen',
        'toleransi_waste_pct',
        'catatan',
    ];

    protected function casts(): array
    {
        return [
            'kuantitas_standar' => 'float',
            'toleransi_waste_pct' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function materialProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'material_product_uid', 'uid');
    }

    public function componentType(): BelongsTo
    {
        return $this->belongsTo(BomComponentType::class, 'component_type_uid', 'uid');
    }
}
