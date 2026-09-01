<?php

namespace Database\Seeders;

use App\Models\AssetCategory;
use App\Models\ChartOfAccount;
use App\Support\StoreContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

class AssetCategorySeeder extends Seeder
{
    public function run(): void
    {
        $storeUid = App::bound(StoreContext::class) ? App::make(StoreContext::class)->uid() : null;

        $categories = [
            [
                'kode' => 'KAT-AST-01',
                'nama' => 'Gedung',
                'coa_asset' => [
                    'kode' => '1-1700',
                    'nama' => 'Gedung',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-1790',
                    'nama' => 'Akumulasi Penyusutan Gedung',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-1410',
                    'nama' => 'Beban Penyusutan Gedung',
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                ],
                'keterangan' => 'Aset berupa bangunan fisik dan renovasi besar',
            ],
            [
                'kode' => 'KAT-AST-02',
                'nama' => 'Kendaraan',
                'coa_asset' => [
                    'kode' => '1-1600',
                    'nama' => 'Kendaraan',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-1690',
                    'nama' => 'Akumulasi Penyusutan Kendaraan',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-1420',
                    'nama' => 'Beban Penyusutan Kendaraan',
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                ],
                'keterangan' => 'Aset berupa motor, mobil operasional, dsb',
            ],
            [
                'kode' => 'KAT-AST-03',
                'nama' => 'Inventaris',
                'coa_asset' => [
                    'kode' => '1-1500',
                    'nama' => 'Peralatan & Inventaris',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-1590',
                    'nama' => 'Akumulasi Penyusutan Peralatan & Inventaris',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-1430',
                    'nama' => 'Beban Penyusutan Inventaris',
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                ],
                'keterangan' => 'Aset berupa komputer kasir, printer, rak display, scanner, AC, dsb',
            ],
            [
                'kode' => 'KAT-AST-04',
                'nama' => 'BDD',
                'coa_asset' => [
                    'kode' => '1-1800',
                    'nama' => 'Biaya Ditangguhkan (BDD)',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-1890',
                    'nama' => 'Akumulasi Amortisasi BDD',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-1440',
                    'nama' => 'Beban Amortisasi BDD',
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                ],
                'keterangan' => 'Biaya yang ditangguhkan / amortisasi jangka panjang',
            ],
        ];

        foreach ($categories as $cat) {
            $coaAsset = ChartOfAccount::firstOrCreate(
                ['kode' => $cat['coa_asset']['kode']],
                $cat['coa_asset']
            );

            $coaAkumulasi = ChartOfAccount::firstOrCreate(
                ['kode' => $cat['coa_akumulasi']['kode']],
                $cat['coa_akumulasi']
            );

            $coaBeban = ChartOfAccount::firstOrCreate(
                ['kode' => $cat['coa_beban']['kode']],
                $cat['coa_beban']
            );

            if ($storeUid !== null) {
                if ($coaAsset->store_uid !== $storeUid) { $coaAsset->store_uid = $storeUid; $coaAsset->saveQuietly(); }
                if ($coaAkumulasi->store_uid !== $storeUid) { $coaAkumulasi->store_uid = $storeUid; $coaAkumulasi->saveQuietly(); }
                if ($coaBeban->store_uid !== $storeUid) { $coaBeban->store_uid = $storeUid; $coaBeban->saveQuietly(); }
            }

            $assetCat = AssetCategory::firstOrCreate(
                ['kode' => $cat['kode']],
                [
                    'nama' => $cat['nama'],
                    'coa_asset_uid' => $coaAsset->uid,
                    'coa_akumulasi_penyusutan_uid' => $coaAkumulasi->uid,
                    'coa_beban_penyusutan_uid' => $coaBeban->uid,
                    'keterangan' => $cat['keterangan'],
                ]
            );

            if ($storeUid !== null && $assetCat->store_uid !== $storeUid) {
                $assetCat->store_uid = $storeUid;
                $assetCat->saveQuietly();
            }
        }
    }
}
