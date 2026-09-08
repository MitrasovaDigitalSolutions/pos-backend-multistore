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

    public function getExistingQuota(): array
    {
        $hargaPerolehanGl = 0;
        $hargaPerolehanTerdaftar = 0;
        $akumulasiPenyusutanGl = 0;
        $akumulasiPenyusutanTerdaftar = 0;

        if ($this->coa_asset_uid) {
            $glDebit = GeneralLedger::where('chart_of_account_uid', $this->coa_asset_uid)->sum('debit');
            $glCredit = GeneralLedger::where('chart_of_account_uid', $this->coa_asset_uid)->sum('credit');

            $mjDebit = ManualJournalLine::where('chart_of_account_uid', $this->coa_asset_uid)
                ->whereHas('manualJournal', fn ($q) => $q->where('status', 'posted'))
                ->sum('debit');
            $mjCredit = ManualJournalLine::where('chart_of_account_uid', $this->coa_asset_uid)
                ->whereHas('manualJournal', fn ($q) => $q->where('status', 'posted'))
                ->sum('credit');

            $hargaPerolehanGl = (int) (($glDebit + $mjDebit) - ($glCredit + $mjCredit));
        }

        if ($this->coa_akumulasi_penyusutan_uid) {
            $glDebit = GeneralLedger::where('chart_of_account_uid', $this->coa_akumulasi_penyusutan_uid)->sum('debit');
            $glCredit = GeneralLedger::where('chart_of_account_uid', $this->coa_akumulasi_penyusutan_uid)->sum('credit');

            $mjDebit = ManualJournalLine::where('chart_of_account_uid', $this->coa_akumulasi_penyusutan_uid)
                ->whereHas('manualJournal', fn ($q) => $q->where('status', 'posted'))
                ->sum('debit');
            $mjCredit = ManualJournalLine::where('chart_of_account_uid', $this->coa_akumulasi_penyusutan_uid)
                ->whereHas('manualJournal', fn ($q) => $q->where('status', 'posted'))
                ->sum('credit');

            $akumulasiPenyusutanGl = (int) (($glCredit + $mjCredit) - ($glDebit + $mjDebit));
        }

        $registeredAssets = $this->assets()
            ->where('sumber_perolehan', 'existing')
            ->whereNotIn('status', ['dihapus', 'void'])
            ->get();

        foreach ($registeredAssets as $asset) {
            $hargaPerolehanTerdaftar += (int) $asset->harga_perolehan;
            $akumulasiPenyusutanTerdaftar += (int) $asset->akumulasi_penyusutan_awal;
        }

        return [
            'harga_perolehan_gl' => max(0, $hargaPerolehanGl),
            'harga_perolehan_terdaftar' => $hargaPerolehanTerdaftar,
            'harga_perolehan_tersedia' => max(0, $hargaPerolehanGl - $hargaPerolehanTerdaftar),
            'akumulasi_penyusutan_gl' => max(0, $akumulasiPenyusutanGl),
            'akumulasi_penyusutan_terdaftar' => $akumulasiPenyusutanTerdaftar,
            'akumulasi_penyusutan_tersedia' => max(0, $akumulasiPenyusutanGl - $akumulasiPenyusutanTerdaftar),
        ];
    }
}
