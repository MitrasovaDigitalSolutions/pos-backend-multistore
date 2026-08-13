<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierSaleItem extends Model
{
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'supplier_sales_uid',
        'product_uid',
        'harga_estimasi',
    ];

    protected function casts(): array
    {
        return [
            'supplier_sales_uid' => 'string',
            'product_uid' => 'string',
            'harga_estimasi' => 'integer',
        ];
    }

    public function supplierSale(): BelongsTo
    {
        return $this->belongsTo(SupplierSale::class, 'supplier_sales_uid', 'uid');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }
}
