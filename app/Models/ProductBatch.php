<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductBatch extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'store_uid',
        'product_uid',
        'batch_number',
        'expired_date',
        'current_stock',
        'initial_stock',
        'buy_price',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'expired_date' => 'date',
            'current_stock' => 'float',
            'initial_stock' => 'float',
            'buy_price' => 'float',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function saleItemBatches(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class, 'product_batch_uid', 'uid');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active')->where('current_stock', '>', 0);
    }

    public function scopeFefo($query)
    {
        return $query->orderBy('expired_date', 'asc');
    }

    public static function generateBatchNumber(string $productUid, string $expiredDate): string
    {
        return 'BTH-' . date('Ymd', strtotime($expiredDate)) . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    }

    public static function findOrCreateOrIncrement(
        string $storeUid,
        string $productUid,
        string $expiredDate,
        float $qty,
        ?float $buyPrice = null,
        ?string $batchNumber = null
    ): self {
        $formattedDate = date('Y-m-d', strtotime($expiredDate));

        $batch = self::withoutGlobalScopes()
            ->where('store_uid', $storeUid)
            ->where('product_uid', $productUid)
            ->whereDate('expired_date', $formattedDate)
            ->first();

        if ($batch) {
            $batch->current_stock += $qty;
            if (in_array($batch->status, ['depleted', 'expired'])) {
                $isNotExpired = strtotime($formattedDate) >= strtotime(date('Y-m-d'));
                if ($isNotExpired && $batch->current_stock > 0) {
                    $batch->status = 'active';
                }
            }
            $batch->save();

            return $batch;
        }

        return self::create([
            'store_uid' => $storeUid,
            'product_uid' => $productUid,
            'batch_number' => $batchNumber ?: self::generateBatchNumber($productUid, $expiredDate),
            'expired_date' => $formattedDate,
            'initial_stock' => $qty,
            'current_stock' => $qty,
            'buy_price' => $buyPrice,
            'status' => 'active',
        ]);
    }
}
