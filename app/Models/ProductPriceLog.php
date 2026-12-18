<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class ProductPriceLog extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    // This log only tracks creation timestamps
    const UPDATED_AT = null;

    protected $fillable = [
        'product_uid',
        'store_uid',
        'user_uid',
        'harga_beli_lama',
        'harga_beli_baru',
        'harga_beli_avg_lama',
        'harga_beli_avg_baru',
        'harga_jual_lama',
        'harga_jual_baru',
        'margin_lama',
        'margin_baru',
        'sumber',
        'referensi_uid',
        'catatan',
    ];

    protected function casts(): array
    {
        return [
            'product_uid' => 'string',
            'store_uid' => 'string',
            'user_uid' => 'string',
            'harga_beli_lama' => 'integer',
            'harga_beli_baru' => 'integer',
            'harga_beli_avg_lama' => 'integer',
            'harga_beli_avg_baru' => 'integer',
            'harga_jual_lama' => 'integer',
            'harga_jual_baru' => 'integer',
            'margin_lama' => 'float',
            'margin_baru' => 'float',
            'referensi_uid' => 'string',
            'created_at' => 'datetime',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    /**
     * Record a price/HPP change row when any monitored pricing field changed numerically.
     */
    public static function recordObservedChange(Model $model, string $productUid, ?string $storeUid): void
    {
        if (! $model->isDirty(['harga_beli', 'harga_beli_avg', 'harga_jual', 'margin'])) {
            return;
        }

        $hargaBeliLama = (int) ($model->getOriginal('harga_beli') ?? 0);
        $hargaBeliBaru = (int) ($model->harga_beli ?? 0);

        $origAvg = $model->getOriginal('harga_beli_avg');
        $currAvg = $model->harga_beli_avg;
        $hargaBeliAvgLama = $origAvg !== null ? (int) $origAvg : null;
        $hargaBeliAvgBaru = $currAvg !== null ? (int) $currAvg : null;

        $hargaJualLama = (int) ($model->getOriginal('harga_jual') ?? 0);
        $hargaJualBaru = (int) ($model->harga_jual ?? 0);

        $origMargin = $model->getOriginal('margin');
        $currMargin = $model->margin;
        $marginLama = $origMargin !== null ? round((float) $origMargin, 2) : null;
        $marginBaru = $currMargin !== null ? round((float) $currMargin, 2) : null;

        $marginChanged = ($marginLama === null) !== ($marginBaru === null)
            || ($marginLama !== null && $marginLama !== $marginBaru);

        $hasNumericChange = $hargaBeliLama !== $hargaBeliBaru
            || $hargaBeliAvgLama !== $hargaBeliAvgBaru
            || $hargaJualLama !== $hargaJualBaru
            || $marginChanged;

        if ($hasNumericChange) {
            self::create([
                'product_uid' => $productUid,
                'store_uid' => $storeUid,
                'user_uid' => Auth::id(), // Null if triggered from console/CLI seeder
                'harga_beli_lama' => $hargaBeliLama,
                'harga_beli_baru' => $hargaBeliBaru,
                'harga_beli_avg_lama' => $hargaBeliAvgLama,
                'harga_beli_avg_baru' => $hargaBeliAvgBaru,
                'harga_jual_lama' => $hargaJualLama,
                'harga_jual_baru' => $hargaJualBaru,
                'margin_lama' => $marginLama,
                'margin_baru' => $marginBaru,
                'sumber' => $model->price_log_sumber ?? 'manual',
                'referensi_uid' => $model->price_log_referensi_uid ?? null,
                'catatan' => $model->price_log_catatan ?? null,
            ]);
        }

        $model->price_log_sumber = null;
        $model->price_log_referensi_uid = null;
        $model->price_log_catatan = null;
    }
}
