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
        'tipe_komisi',
        'nilai_komisi',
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
        'nilai_komisi' => 'decimal:2',
        'validated_at' => 'datetime',
    ];

    protected $appends = [
        'harga_beli_pusat',
        'harga_beli_cabang',
        'harga_jual_cabang',
        'laba_cabang',
    ];

    public function getHargaBeliPusatAttribute(): ?int
    {
        return $this->harga_beli_avg ? (int) $this->harga_beli_avg : null;
    }

    public function getHargaBeliCabangAttribute(): ?float
    {
        return $this->attributes['harga_pasok_pusat'] !== null ? (float) $this->attributes['harga_pasok_pusat'] : null;
    }

    public function getHargaJualCabangAttribute(): ?float
    {
        return $this->attributes['harga_jual_pusat'] !== null ? (float) $this->attributes['harga_jual_pusat'] : null;
    }

    public function getLabaCabangAttribute(): ?float
    {
        if ($this->attributes['harga_jual_pusat'] === null || $this->attributes['harga_pasok_pusat'] === null) {
            return null;
        }
        return max(0, (float) $this->attributes['harga_jual_pusat'] - (float) $this->attributes['harga_pasok_pusat']);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}