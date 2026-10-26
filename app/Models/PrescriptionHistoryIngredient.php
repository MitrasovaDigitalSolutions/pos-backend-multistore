<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PrescriptionHistoryIngredient extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'prescription_history_uid',
        'product_uid',
        'nama_produk',
        'kuantitas',
        'harga_satuan',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'kuantitas' => 'float',
            'harga_satuan' => 'float',
            'subtotal' => 'float',
        ];
    }

    public function history(): BelongsTo
    {
        return $this->belongsTo(PrescriptionHistory::class, 'prescription_history_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}
