<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductStore extends Model
{
    use BelongsToStore;
    protected $primaryKey = 'id';

    // Transient attributes used to pass logging context to ProductStoreObserver::updated
    public ?string $price_log_sumber = null;
    public ?string $price_log_referensi_uid = null;
    public ?string $price_log_catatan = null;

    protected static function booted(): void
    {
        static::observe(\App\Observers\ProductStoreObserver::class);
    }

    protected $fillable = [
        'product_uid',
        'store_uid',
        'stok',
        'harga_beli',
        'harga_jual',
        'harga_beli_avg',
        'harga_grosir',
        'min_qty_grosir',
        'is_grosir',
        'margin',
        'status',
        'is_konsinyasi_internal',
    ];

    protected $casts = [
        'stok' => 'decimal:3',
        'harga_beli' => 'integer',
        'harga_jual' => 'integer',
        'harga_beli_avg' => 'integer',
        'harga_grosir' => 'integer',
        'min_qty_grosir' => 'integer',
        'is_grosir' => 'boolean',
        'is_konsinyasi_internal' => 'boolean',
        'margin' => 'decimal:2',
    ];

    protected $appends = [
        'harga_beli_cabang',
        'harga_jual_cabang',
        'laba_cabang',
    ];

    public function getHargaBeliCabangAttribute(): ?int
    {
        return $this->is_konsinyasi_internal ? (int) ($this->harga_beli ?? 0) : null;
    }

    public function getHargaJualCabangAttribute(): ?int
    {
        return $this->is_konsinyasi_internal ? (int) ($this->harga_jual ?? 0) : null;
    }

    public function getLabaCabangAttribute(): ?int
    {
        if (! $this->is_konsinyasi_internal) {
            return null;
        }
        return max(0, (int) ($this->harga_jual ?? 0) - (int) ($this->harga_beli ?? 0));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }
}

