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
        'akumulasi_penyusutan_awal',
        'total_penyusutan',
        'nilai_buku',
        'sumber_perolehan',
        'cash_account_uid',
        'offset_coa_uid',
        'status',
        'tanggal_jual',
        'nominal_jual',
        'nilai_buku_saat_jual',
        'selisih_jual',
        'jual_cash_account_uid',
        'jual_offset_coa_uid',
        'catatan_jual',
        'catatan',
        'created_by',
    ];

    protected $appends = ['can_delete'];

    protected function casts(): array
    {
        return [
            'tanggal_perolehan' => 'date',
            'tanggal_jual' => 'date',
            'harga_perolehan' => 'integer',
            'nilai_residu' => 'integer',
            'akumulasi_penyusutan_awal' => 'integer',
            'total_penyusutan' => 'integer',
            'nilai_buku' => 'integer',
            'nominal_jual' => 'integer',
            'nilai_buku_saat_jual' => 'integer',
            'selisih_jual' => 'integer',
        ];
    }

    public function getCanDeleteAttribute(): bool
    {
        if ($this->status === 'dihapus' || $this->status === 'void' || $this->status === 'dijual') {
            return false;
        }

        return $this->penyusutan()->count() === 0;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_uid', 'uid');
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_uid', 'uid');
    }

    public function jualCashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'jual_cash_account_uid', 'uid');
    }

    public function offsetCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'offset_coa_uid', 'uid');
    }

    public function jualOffsetCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'jual_offset_coa_uid', 'uid');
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
        return $this->hasOne(CashLedger::class, 'asset_uid', 'uid')->where('kategori', 'asset_purchase');
    }

    public function cashLedgerSale(): HasOne
    {
        return $this->hasOne(CashLedger::class, 'asset_uid', 'uid')->where('kategori', 'asset_sale');
    }

    public function cashLedgers(): HasMany
    {
        return $this->hasMany(CashLedger::class, 'asset_uid', 'uid');
    }

    protected static function booted(): void
    {
        static::creating(function (Asset $asset) {
            if (empty($asset->nomor_aset)) {
                $datePrefix = Carbon::parse($asset->tanggal_perolehan)->format('Ym');
                $prefix = 'AST-' . $datePrefix . '-';

                $maxSeq = static::withoutGlobalScopes()
                    ->where('nomor_aset', 'LIKE', $prefix . '%')
                    ->get(['nomor_aset'])
                    ->map(function ($item) use ($prefix) {
                        if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $item->nomor_aset, $matches)) {
                            return (int) $matches[1];
                        }
                        return 0;
                    })
                    ->max() ?? 0;

                $seq = $maxSeq + 1;
                $guard = 0;

                do {
                    $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                    $exists = static::withoutGlobalScopes()->where('nomor_aset', $candidate)->exists();
                    if ($exists) {
                        $seq++;
                    }
                    $guard++;
                } while ($exists && $guard < 1000);

                $asset->nomor_aset = $candidate;
            }

            if (empty($asset->nilai_buku)) {
                $asset->nilai_buku = (int) $asset->harga_perolehan - (int) ($asset->total_penyusutan ?? 0);
            }

            if (empty($asset->created_by) && auth('sanctum')->check()) {
                $asset->created_by = auth('sanctum')->id();
            }
        });

        static::deleting(function (Asset $asset) {
            $asset->cashLedgers->each->delete();
        });
    }
}
