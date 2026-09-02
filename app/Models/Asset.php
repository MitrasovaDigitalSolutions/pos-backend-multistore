<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Asset extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'store_uid',
        'nomor_aset',
        'asset_category_uid',
        'nama',
        'kode_aset',
        'tanggal_perolehan',
        'harga_perolehan',
        'nilai_residu',
        'total_penyusutan',
        'nilai_buku',
        'sumber_perolehan',
        'cash_account_uid',
        'offset_coa_uid',
        'status',
        'catatan',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_perolehan' => 'date',
            'harga_perolehan' => 'integer',
            'nilai_residu' => 'integer',
            'total_penyusutan' => 'integer',
            'nilai_buku' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function offsetCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'offset_coa_uid', 'uid');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'uid');
    }

    public function penyusutan(): HasMany
    {
        return $this->hasMany(AssetPenyusutan::class, 'asset_uid', 'uid');
    }

    public function cashLedger(): HasOne
    {
        return $this->hasOne(CashLedger::class, 'asset_uid', 'uid');
    }

    protected static function booted(): void
    {
        static::creating(function (Asset $asset) {
            if (empty($asset->nomor_aset)) {
                $datePrefix = Carbon::parse($asset->tanggal_perolehan)->format('Ym');
                $count = static::whereDate('tanggal_perolehan', '>=', Carbon::parse($asset->tanggal_perolehan)->startOfMonth())
                    ->whereDate('tanggal_perolehan', '<=', Carbon::parse($asset->tanggal_perolehan)->endOfMonth())
                    ->count() + 1;
                $asset->nomor_aset = 'AST-' . $datePrefix . '-' . str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            }

            if (empty($asset->nilai_buku)) {
                $asset->nilai_buku = (int) $asset->harga_perolehan - (int) ($asset->total_penyusutan ?? 0);
            }

            if (empty($asset->created_by) && auth('sanctum')->check()) {
                $asset->created_by = auth('sanctum')->id();
            }
        });

        static::deleting(function (Asset $asset) {
            $asset->cashLedger?->delete();
        });
    }
}
