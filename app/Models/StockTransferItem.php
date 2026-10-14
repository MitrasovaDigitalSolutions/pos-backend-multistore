<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransferItem extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'stock_transfer_uid',
        'product_uid',
        'kuantitas',
        'kuantitas_diterima',
        'kuantitas_return',
        'kuantitas_koreksi',
        'keterangan',
        'status',
        'jenis_selisih',
        'jenis_validasi',
        'validated_at',
        'stok_sebelum_source',
        'stok_sesudah_source',
        'stok_sebelum_dest',
        'stok_sesudah_dest',
        'harga_beli_avg',
        'harga_pasok_pusat',
        'harga_jual_pusat',
    ];

    protected $casts = [
        'kuantitas' => 'float',
        'kuantitas_diterima' => 'float',
        'kuantitas_return' => 'float',
        'kuantitas_koreksi' => 'float',
        'stok_sebelum_source' => 'float',
        'stok_sesudah_source' => 'float',
        'stok_sebelum_dest' => 'float',
        'stok_sesudah_dest' => 'float',
        'harga_beli_avg' => 'integer',
        'harga_pasok_pusat' => 'decimal:2',
        'harga_jual_pusat' => 'decimal:2',
        'validated_at' => 'datetime',
    ];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}