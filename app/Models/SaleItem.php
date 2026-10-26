<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class SaleItem extends Model
{
    use BelongsToStore;
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_uid',
        'sale_uid',
        'product_uid',
        'nama_produk',
        'barcode',
        'harga_satuan',
        'harga_beli',
        'consignment_receiving_item_uid',
        'kuantitas',
        'subtotal',
        'is_taxable',
        'diskon_item',
        'is_konsinyasi_internal',
        'harga_pasok',
        'fee_komisi_toko',
        'remittance_status',
        'store_remittance_uid',
    ];

    protected function casts(): array
    {
        return [
            'sale_uid' => 'string',
            'product_uid' => 'string',
            'harga_satuan' => 'integer',
            'harga_beli' => 'integer',
            'consignment_receiving_item_uid' => 'string',
            'kuantitas' => 'float',
            'subtotal' => 'integer',
            'is_taxable' => 'boolean',
            'diskon_item' => 'integer',
            'is_konsinyasi_internal' => 'boolean',
            'harga_pasok' => 'decimal:2',
            'fee_komisi_toko' => 'decimal:2',
            'remittance_status' => 'string',
            'store_remittance_uid' => 'string',
        ];
    }

    protected $appends = [
        'harga_beli_cabang',
        'harga_jual_cabang',
        'laba_cabang',
    ];

    public function getHargaBeliCabangAttribute(): ?float
    {
        return $this->attributes['harga_pasok'] !== null ? (float) $this->attributes['harga_pasok'] : null;
    }

    public function getHargaJualCabangAttribute(): ?float
    {
        return $this->attributes['harga_satuan'] !== null ? (float) $this->attributes['harga_satuan'] : null;
    }

    public function getLabaCabangAttribute(): ?float
    {
        return $this->attributes['fee_komisi_toko'] !== null ? (float) $this->attributes['fee_komisi_toko'] : null;
    }

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(StoreRemittance::class, 'store_remittance_uid', 'uid');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function saleItemBatches(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class, 'sale_item_uid', 'uid');
    }
}

