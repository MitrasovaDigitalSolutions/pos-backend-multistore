<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Product extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    public ?string $price_log_sumber = null;
    public ?string $price_log_referensi_uid = null;
    public ?string $price_log_catatan = null;

    protected $fillable = [
        'category_uid',
        'brand_uid',
        'unit_uid',
        'nama',
        'satuan',
        'merek',
        'barcode',
        'archived_barcode',
        'archived_at',
        'stok',
        'harga',
        'harga_beli',
        'harga_beli_avg',
        'harga_jual',
        'harga_grosir',
        'min_qty_grosir',
        'is_grosir',
        'margin',
        'status',
        'image_path',
        'is_jasa',
        'is_raw_material',
        'created_by_user',
        'created_by_toko',
    ];

    protected $appends = ['image_url', 'harga', 'sku'];

    protected function casts(): array
    {
        return [
            'category_uid' => 'string',
            'brand_uid' => 'string',
            'stok' => 'float',
            'harga' => 'integer',
            'harga_beli' => 'integer',
            'harga_beli_avg' => 'integer',
            'harga_jual' => 'integer',
            'harga_grosir' => 'integer',
            'min_qty_grosir' => 'integer',
            'is_grosir' => 'boolean',
            'margin' => 'float',
            'is_jasa' => 'boolean',
            'is_raw_material' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted()
    {
        static::observe(\App\Observers\ProductObserver::class);

        static::saving(function (Product $product) {
            if ($product->is_jasa) {
                $product->stok = 0;
            }

            $hargaBeli = (int) ($product->harga_beli ?? 0);
            // Fallback to harga if harga_jual is not set
            $hargaJual = (int) ($product->harga_jual ?? $product->harga ?? 0);
            $margin = $product->margin !== null ? (float) $product->margin : null;

            if ($hargaBeli > 0) {
                if ($margin === null) {
                    $product->margin = round((($hargaJual - $hargaBeli) / $hargaBeli) * 100, 2);
                } elseif ($hargaJual === 0) {
                    $product->harga_jual = (int) round($hargaBeli * (1 + $margin / 100));
                } else {
                    if ($product->isDirty('margin') && !$product->isDirty('harga_jual')) {
                        $product->harga_jual = (int) round($hargaBeli * (1 + $margin / 100));
                    } else {
                        $product->margin = round((($hargaJual - $hargaBeli) / $hargaBeli) * 100, 2);
                    }
                }
            } else {
                $product->margin = 0.00;
            }
        });
    }

    /**
     * Backward-compatible accessor for harga (maps to harga_jual).
     */
    public function getHargaAttribute(): int
    {
        return (int) ($this->attributes['harga_jual'] ?? 0);
    }

    /**
     * Backward-compatible accessor for sku (maps to barcode).
     */
    public function getSkuAttribute(): ?string
    {
        return $this->attributes['barcode'] ?? null;
    }

    /**
     * Backward-compatible mutator for harga (maps to harga_jual).
     */
    public function setHargaAttribute($value): void
    {
        $this->harga_jual = $value;
    }


    /**
     * Get the fully qualified URL to the product's image.
     */
    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::url($this->image_path) : null;
    }

    /**
     * Generate a unique EAN-13 barcode for internal use.
     */
    public static function generateUniqueBarcode(): string
    {
        do {
            // EAN-13 internal country prefix is typically '20' to '29' (we use '20')
            // Generate 10 random digits to make 12 digits total
            $digits = '20' . str_pad((string)random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
            
            // Calculate EAN-13 checksum (13th digit)
            $sum = 0;
            for ($i = 0; $i < 12; $i++) {
                $digit = (int)$digits[$i];
                $sum += ($i % 2 === 0) ? $digit : $digit * 3;
            }
            $remainder = $sum % 10;
            $checksum = $remainder === 0 ? 0 : 10 - $remainder;
            
            $barcode = $digits . $checksum;
        } while (self::where('barcode', $barcode)->exists());

        return $barcode;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_uid', 'uid');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_uid', 'uid');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_uid', 'uid');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'product_uid', 'uid');
    }

    public function transactionItems(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'product_uid', 'uid');
    }

    public function priceLogs(): HasMany
    {
        return $this->hasMany(ProductPriceLog::class, 'product_uid', 'uid');
    }

    public function productStores(): HasMany
    {
        return $this->hasMany(ProductStore::class, 'product_uid', 'uid');
    }

    public function boms(): HasMany
    {
        return $this->hasMany(ProductBom::class, 'product_uid', 'uid');
    }

    public function usedInBoms(): HasMany
    {
        return $this->hasMany(ProductBom::class, 'material_product_uid', 'uid');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user', 'uid');
    }

    public function createdByToko(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'created_by_toko', 'uid');
    }

    /**
     * The store_uid of the currently resolved store context, or null when
     * multistore is disabled or no context is bound (e.g. CLI / queue jobs).
     */
    public static function resolvedStoreUid(): ?string
    {
        if (!\App\Support\StoreContext::enabled()) {
            return null;
        }

        if (!app()->bound(\App\Support\StoreContext::class)) {
            return null;
        }

        return app(\App\Support\StoreContext::class)->uid();
    }

    /**
     * The product_stores row for a given store, or null when multistore is
     * disabled or the product isn't assigned to that store yet.
     */
    public function storeRecord(?string $storeUid = null): ?ProductStore
    {
        $storeUid = $storeUid ?? self::resolvedStoreUid();

        if (!$storeUid) {
            return null;
        }

        if ($this->relationLoaded('productStores')) {
            return $this->productStores->firstWhere('store_uid', $storeUid);
        }

        // ponytail: bypass BelongsToStore global scope — we filter by store_uid explicitly,
        // and the scope (keyed on StoreContext::uid()) can hide rows from other stores.
        return $this->productStores()->withoutGlobalScopes()->where('store_uid', $storeUid)->first();
    }

    /**
     * Get-or-create the product_stores row for a store (seeded from the global
     * product columns). Used by stock/price mutations so a store always has a row.
     */
    public function storeRecordOrCreate(string $storeUid): ProductStore
    {
        // ponytail: bypass BelongsToStore global scope — we filter by store_uid explicitly,
        // and the scope (keyed on StoreContext::uid()) can hide rows from other stores,
        // causing firstOrCreate to INSERT again → unique violation.
        return $this->productStores()->withoutGlobalScopes()->firstOrCreate(
            ['store_uid' => $storeUid],
            [
                'stok' => $this->stok ?? 0,
                'harga_beli' => $this->harga_beli ?? 0,
                'harga_jual' => $this->harga_jual ?? 0,
                'harga_beli_avg' => $this->harga_beli_avg,
                'harga_grosir' => $this->harga_grosir,
                'min_qty_grosir' => $this->min_qty_grosir,
                'is_grosir' => $this->is_grosir ?? false,
                'margin' => $this->margin ?? 0,
                'status' => 'active',
            ]
        );
    }

    /**
     * Returns the model that owns this product's stock & price for the given
     * store: the product_stores pivot row in multistore mode, or the product
     * itself otherwise. Callers mutate stok/harga_* uniformly on the result.
     */
    public function stockPriceRecord(?string $storeUid = null): ProductStore|Product
    {
        if (\App\Support\StoreContext::enabled() && $storeUid) {
            return $this->storeRecordOrCreate($storeUid);
        }

        return $this;
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ProductBatch::class, 'product_uid', 'uid');
    }

    public function unitConversions(): HasMany
    {
        return $this->hasMany(ProductUnitConversion::class, 'product_uid', 'uid');
    }
}
