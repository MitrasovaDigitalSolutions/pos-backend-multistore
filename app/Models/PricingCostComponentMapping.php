<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PricingCostComponentMapping extends Model
{
    use BelongsToStore;
    use HasFactory;
    use HasUuids;

    protected $primaryKey = 'uid';

    public const COMPONENT_RAW_MATERIAL_HPP = 'raw_material_hpp';
    public const COMPONENT_DIRECT_BATCH_COST = 'direct_batch_cost';
    public const COMPONENT_MONTHLY_OVERHEAD = 'monthly_overhead';

    protected $fillable = [
        'store_uid',
        'expense_category_uid',
        'cost_component',
        'is_active',
        'catatan',
        'created_by_uid',
        'updated_by_uid',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'expense_category_uid' => 'string',
            'cost_component' => 'string',
            'is_active' => 'boolean',
            'created_by_uid' => 'string',
            'updated_by_uid' => 'string',
        ];
    }

    /**
     * The 3 permanent hardcoded pricing cost layers.
     */
    public static function validComponents(): array
    {
        return [
            self::COMPONENT_RAW_MATERIAL_HPP,
            self::COMPONENT_DIRECT_BATCH_COST,
            self::COMPONENT_MONTHLY_OVERHEAD,
        ];
    }

    /**
     * Structured metadata for the 3 hardcoded pricing layers displayed on the drag-and-drop board.
     */
    public static function componentDefinitions(): array
    {
        return [
            [
                'key' => self::COMPONENT_DIRECT_BATCH_COST,
                'order' => 2,
                'name' => 'Biaya Langsung per Batch',
                'primary_source' => 'production_additional_costs',
                'description' => 'Dialokasikan spesifik ke produk yang dihasilkan batch produksi terkait dalam 30 hari.',
                'safety_note' => 'Jangan campur dengan kategori pembelian kain/benang stok gudang.',
            ],
            [
                'key' => self::COMPONENT_MONTHLY_OVERHEAD,
                'order' => 3,
                'name' => 'Biaya Bulanan',
                'primary_source' => 'expenses',
                'description' => 'Total pengeluaran non-batch dalam window dibagi total qty produksi bagus toko.',
                'safety_note' => 'Biaya aset/capex (mis. beli mesin) sebaiknya dibiarkan di panel Belum Ter-assign.',
            ],
            [
                'key' => self::COMPONENT_RAW_MATERIAL_HPP,
                'order' => 1,
                'name' => 'HPP Bahan Baku',
                'primary_source' => 'product_stores.harga_beli_avg',
                'description' => 'Sumber utama otomatis dari HPP bahan produksi; drop-zone hanya opsional untuk bahan penunjang non-stok.',
                'safety_note' => 'Jangan tarik kategori pembelian kain/benang yang sudah masuk stok gudang agar tidak double-counting.',
            ],
        ];
    }

    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_uid', 'uid');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_uid', 'uid');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_uid', 'uid');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_uid', 'uid');
    }
}
