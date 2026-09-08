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
                    'kode' => '1-2200',
                    'nama' => 'Gedung & Bangunan',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-2290',
                    'nama' => 'Akumulasi Penyusutan Gedung',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-4100',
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
                    'kode' => '1-2400',
                    'nama' => 'Kendaraan Operasional',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-2490',
                    'nama' => 'Akumulasi Penyusutan Kendaraan',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-4300',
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
                    'kode' => '1-2300',
                    'nama' => 'Peralatan & Inventaris',
                    'tipe' => 'asset',
                    'saldo_normal' => 'debit',
                ],
                'coa_akumulasi' => [
                    'kode' => '1-2390',
                    'nama' => 'Akumulasi Penyusutan Peralatan & Inventaris',
                    'tipe' => 'asset',
                    'saldo_normal' => 'kredit',
                ],
                'coa_beban' => [
                    'kode' => '5-4200',
                    'nama' => 'Beban Penyusutan Peralatan & Inventaris',
                    'tipe' => 'expense',
                    'saldo_normal' => 'debit',
                ],
                'keterangan' => 'Aset berupa komputer kasir, printer, rak display, scanner, AC, dsb',
            ],
        ];

        foreach ($categories as $cat) {
            $searchAsset = ['kode' => $cat['coa_asset']['kode']];
            $searchAkum = ['kode' => $cat['coa_akumulasi']['kode']];
            $searchBeban = ['kode' => $cat['coa_beban']['kode']];
            if ($storeUid !== null) {
                $searchAsset['store_uid'] = $storeUid;
                $searchAkum['store_uid'] = $storeUid;
                $searchBeban['store_uid'] = $storeUid;
            }

            $coaAsset = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                $searchAsset,
                array_merge($cat['coa_asset'], ['store_uid' => $storeUid])
            );

            $coaAkumulasi = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                $searchAkum,
                array_merge($cat['coa_akumulasi'], ['store_uid' => $storeUid])
            );

            $coaBeban = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                $searchBeban,
                array_merge($cat['coa_beban'], ['store_uid' => $storeUid])
            );

            $searchCat = ['kode' => $cat['kode']];
            if ($storeUid !== null) {
                $searchCat['store_uid'] = $storeUid;
            }

            $assetCat = AssetCategory::withoutGlobalScopes()->firstOrCreate(
                $searchCat,
                [
                    'nama' => $cat['nama'],
                    'coa_asset_uid' => $coaAsset->uid,
                    'coa_akumulasi_penyusutan_uid' => $coaAkumulasi->uid,
                    'coa_beban_penyusutan_uid' => $coaBeban->uid,
                    'keterangan' => $cat['keterangan'],
                    'store_uid' => $storeUid,
                ]
            );
        }
    }
}
