<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BomComponentType extends Model
{
    use HasUuids;
    use HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'kode',
        'nama',
        'kategori_bisnis',
        'is_main_driver',
        'deskripsi',
    ];

    protected function casts(): array
    {
        return [
            'is_main_driver' => 'boolean',
        ];
    }

    public function productBoms(): HasMany
    {
        return $this->hasMany(ProductBom::class, 'component_type_uid', 'uid');
    }
}
