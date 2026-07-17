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
        'keterangan',
        'stok_sebelum_source',
        'stok_sesudah_source',
        'stok_sebelum_dest',
        'stok_sesudah_dest',
        'harga_beli_avg',
    ];

    protected $casts = [
        'kuantitas' => 'decimal:3',
        'kuantitas_diterima' => 'decimal:3',
        'stok_sebelum_source' => 'decimal:3',
        'stok_sesudah_source' => 'decimal:3',
        'stok_sebelum_dest' => 'decimal:3',
        'stok_sesudah_dest' => 'decimal:3',
        'harga_beli_avg' => 'integer',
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