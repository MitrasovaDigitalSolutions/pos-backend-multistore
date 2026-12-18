<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPriceRecommendation extends Model
{
    use BelongsToStore;
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    public const MARGIN_MODE_PRESERVE_NET = 'preserve_net_margin';
    public const MARGIN_MODE_APPLY_MASTER = 'apply_master_margin';

    public const STATUS_CALCULATED = 'calculated';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_SUPERSEDED = 'superseded';

    public const ACTION_INCREASE = 'increase';
    public const ACTION_DECREASE = 'decrease';
    public const ACTION_STABLE = 'stable';
    public const ACTION_HOLD = 'hold';

    protected $fillable = [
        'store_uid',
        'product_uid',
        'lookback_days',
        'window_start',
        'window_end',
        'margin_mode',
        'total_store_production_qty',
        'product_production_qty',
        'raw_material_hpp',
        'direct_production_cost_per_unit',
        'general_overhead_per_unit',
        'full_cost_per_unit',
        'previous_raw_material_hpp',
        'previous_full_cost_per_unit',
        'current_selling_price',
        'master_margin_percent',
        'actual_net_margin_percent',
        'target_margin_percent',
        'rounding_step',
        'min_change_threshold',
        'raw_recommended_price',
        'recommended_selling_price',
        'applied_selling_price',
        'price_delta',
        'price_delta_percent',
        'action_suggestion',
        'status',
        'warnings_json',
        'breakdown_json',
        'calculated_by_uid',
        'applied_by_uid',
        'calculated_at',
        'expires_at',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'product_uid' => 'string',
            'lookback_days' => 'integer',
            'window_start' => 'date:Y-m-d',
            'window_end' => 'date:Y-m-d',
            'margin_mode' => 'string',
            'total_store_production_qty' => 'float',
            'product_production_qty' => 'float',
            'raw_material_hpp' => 'integer',
            'direct_production_cost_per_unit' => 'integer',
            'general_overhead_per_unit' => 'integer',
            'full_cost_per_unit' => 'integer',
            'previous_raw_material_hpp' => 'integer',
            'previous_full_cost_per_unit' => 'integer',
            'current_selling_price' => 'integer',
            'master_margin_percent' => 'float',
            'actual_net_margin_percent' => 'float',
            'target_margin_percent' => 'float',
            'rounding_step' => 'integer',
            'min_change_threshold' => 'integer',
            'raw_recommended_price' => 'integer',
            'recommended_selling_price' => 'integer',
            'applied_selling_price' => 'integer',
            'price_delta' => 'integer',
            'price_delta_percent' => 'float',
            'action_suggestion' => 'string',
            'status' => 'string',
            'warnings_json' => 'array',
            'breakdown_json' => 'array',
            'calculated_by_uid' => 'string',
            'applied_by_uid' => 'string',
            'calculated_at' => 'datetime',
            'expires_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public static function validMarginModes(): array
    {
        return [
            self::MARGIN_MODE_PRESERVE_NET,
            self::MARGIN_MODE_APPLY_MASTER,
        ];
    }

    public function isFresh(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isFuture();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function calculatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by_uid', 'uid');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by_uid', 'uid');
    }
}
