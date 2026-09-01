<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetCategory extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'store_uid',
        'kode',
        'nama',
        'coa_asset_uid',
        'coa_akumulasi_penyusutan_uid',
        'coa_beban_penyusutan_uid',
        'keterangan',
    ];

    public function coaAsset(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_asset_uid', 'uid');
    }

    public function coaAkumulasiPenyusutan(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_akumulasi_penyusutan_uid', 'uid');
    }

    public function coaBebanPenyusutan(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_beban_penyusutan_uid', 'uid');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'asset_category_uid', 'uid');
    }
}
