<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        // 3-Level hierarchy matching production standard (posapp) + multistore additions
        $accounts = [
            // ASET (1-xxxx)
            ['kode' => '1-0000', 'nama' => 'Aset', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => null],
            ['kode' => '1-1000', 'nama' => 'Aset Lancar', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-0000'],
            ['kode' => '1-1100', 'nama' => 'Kas', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1200', 'nama' => 'Bank', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1300', 'nama' => 'Piutang Usaha', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1350', 'nama' => 'Mutasi Stok Antartoko', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1390', 'nama' => 'Penyisihan Piutang Tak Tertagih (PPAP)', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1400', 'nama' => 'Persediaan Barang Dagangan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-1500', 'nama' => 'Biaya Dibayar Dimuka (BDD)', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-1000'],
            ['kode' => '1-2000', 'nama' => 'Aset Tetap', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-0000'],
            ['kode' => '1-2100', 'nama' => 'Tanah', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2200', 'nama' => 'Gedung', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2290', 'nama' => 'Akum. Penyusutan Gedung', 'tipe' => 'asset', 'saldo_normal' => 'kredit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2300', 'nama' => 'Inventaris', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2390', 'nama' => 'Akumulasi Penyusutan Inventaris', 'tipe' => 'asset', 'saldo_normal' => 'kredit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2400', 'nama' => 'Kendaraan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-2000'],
            ['kode' => '1-2490', 'nama' => 'Akumulasi Penyusutan Kendaraan', 'tipe' => 'asset', 'saldo_normal' => 'kredit', 'parent_kode' => '1-2000'],
            ['kode' => '1-3000', 'nama' => 'Aset Lainnya', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-0000'],
            ['kode' => '1-3100', 'nama' => 'Aset Lain-lain', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_kode' => '1-3000'],

            // KEWAJIBAN (2-xxxx)
            ['kode' => '2-0000', 'nama' => 'Kewajiban', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => null],
            ['kode' => '2-1000', 'nama' => 'Kewajiban Jangka Pendek', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-0000'],
            ['kode' => '2-1100', 'nama' => 'Utang Sales', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-1150', 'nama' => 'Hutang Konsinyasi', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-1180', 'nama' => 'Hutang Titipan Kas Pusat', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-1200', 'nama' => 'Utang Pajak (PPN Keluaran)', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-1300', 'nama' => 'Utang Gaji', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-1400', 'nama' => 'Utang Lain-lain Jangka Pendek', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-1000'],
            ['kode' => '2-2000', 'nama' => 'Kewajiban Jangka Panjang', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-0000'],
            ['kode' => '2-2100', 'nama' => 'Utang Bank', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-2000'],
            ['kode' => '2-2200', 'nama' => 'Utang Lain-lain Jangka Panjang', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_kode' => '2-2000'],

            // EKUITAS (3-xxxx)
            ['kode' => '3-0000', 'nama' => 'Ekuitas', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => null],
            ['kode' => '3-1000', 'nama' => 'Modal Perusahaan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-0000'],
            ['kode' => '3-1100', 'nama' => 'Modal', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-1000'],
            ['kode' => '3-2000', 'nama' => 'Dana', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-0000'],
            ['kode' => '3-2100', 'nama' => 'Dana Pengembangan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-2000'],
            ['kode' => '3-2200', 'nama' => 'Dana THR/Prestasi Karyawan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-2000'],
            ['kode' => '3-2300', 'nama' => 'Dana Pendidikan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-2000'],
            ['kode' => '3-2400', 'nama' => 'Dana Sosial', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-2000'],
            ['kode' => '3-2500', 'nama' => 'Dana Kesehatan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-2000'],
            ['kode' => '3-3000', 'nama' => 'Sisa Hasil Usaha', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-0000'],
            ['kode' => '3-3200', 'nama' => 'SHU Tahun Lalu', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_kode' => '3-3000'],

            // PENDAPATAN (4-xxxx)
            ['kode' => '4-0000', 'nama' => 'Pendapatan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => null],
            ['kode' => '4-1000', 'nama' => 'Pendapatan Usaha', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-0000'],
            ['kode' => '4-1100', 'nama' => 'Pendapatan Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-1000'],
            ['kode' => '4-1200', 'nama' => 'Diskon Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-1000'],
            ['kode' => '4-1300', 'nama' => 'Pendapatan Komisi Toko', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-1000'],
            ['kode' => '4-2000', 'nama' => 'Pendapatan Lainnya', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-0000'],
            ['kode' => '4-2100', 'nama' => 'Pendapatan Lain-lain', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-2000'],
            ['kode' => '4-2200', 'nama' => 'Pendapatan Selisih Persediaan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-2000'],
            ['kode' => '4-2300', 'nama' => 'Pendapatan Selisih Kas', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-2000'],
            ['kode' => '4-2400', 'nama' => 'Pendapatan Selisih Pembulatan Produksi', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_kode' => '4-2000'],

            // BEBAN (5-xxxx)
            ['kode' => '5-0000', 'nama' => 'Beban', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => null],
            ['kode' => '5-1000', 'nama' => 'Harga Pokok Penjualan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-1100', 'nama' => 'Harga Pokok Penjualan (HPP)', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-1000'],
            ['kode' => '5-1200', 'nama' => 'Biaya Cucian', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-1000'],
            ['kode' => '5-1300', 'nama' => 'Beban Selisih Persediaan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-1000'],
            ['kode' => '5-2000', 'nama' => 'Beban Tenaga Kerja', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-2100', 'nama' => 'Biaya Gaji/Personalia', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-2000'],
            ['kode' => '5-2200', 'nama' => 'Biaya THR/ Prestasi Karyawan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-2000'],
            ['kode' => '5-2300', 'nama' => 'Biaya Kesejahteraan Hari Tua', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-2000'],
            ['kode' => '5-3000', 'nama' => 'Beban Umum & Administrasi', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-3100', 'nama' => 'Biaya Operasional', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3200', 'nama' => 'Biaya Listrik/PDAM/Pulsa', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3300', 'nama' => 'Biaya Sewa Kendaraan/ Seragam', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3400', 'nama' => 'Biaya Transportasi/BBM', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3500', 'nama' => 'Biaya Makan & Minum', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3600', 'nama' => 'Biaya Administrasi', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-3700', 'nama' => 'Biaya Perawatan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-3000'],
            ['kode' => '5-4000', 'nama' => 'Beban Penyusutan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-4100', 'nama' => 'Biaya Penyusutan Gedung', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-4000'],
            ['kode' => '5-4200', 'nama' => 'Biaya Penyusutan Inventaris', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-4000'],
            ['kode' => '5-4300', 'nama' => 'Biaya Penyusutan Kendaraan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-4000'],
            ['kode' => '5-5000', 'nama' => 'Beban Keuangan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-5100', 'nama' => 'Bunga Pinjaman Bank', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-5000'],
            ['kode' => '5-5200', 'nama' => 'Biaya PPAP', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-5000'],
            ['kode' => '5-5300', 'nama' => 'Biaya Pajak Kendaraan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-5000'],
            ['kode' => '5-5400', 'nama' => 'Biaya Dibayar Dimuka', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-5000'],
            ['kode' => '5-6000', 'nama' => 'Beban Lain-lain', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-0000'],
            ['kode' => '5-6100', 'nama' => 'Biaya Kekurangan Kas', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-6000'],
            ['kode' => '5-6200', 'nama' => 'Biaya Diskon / Retur', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-6000'],
            ['kode' => '5-6300', 'nama' => 'Biaya Lain-lain', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-6000'],
            ['kode' => '5-6400', 'nama' => 'Beban Selisih Pembulatan Produksi', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-6000'],
            ['kode' => '5-6500', 'nama' => 'Beban Kerugian Reject Produksi', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_kode' => '5-6000'],
        ];

        // 1. Create/update all accounts
        foreach ($accounts as $item) {
            ChartOfAccount::updateOrCreate(
                ['kode' => $item['kode']],
                [
                    'nama' => $item['nama'],
                    'tipe' => $item['tipe'],
                    'saldo_normal' => $item['saldo_normal'],
                ]
            );
        }

        // 2. Link parent_uid by parent_kode
        $allCoas = ChartOfAccount::pluck('uid', 'kode');
        foreach ($accounts as $item) {
            $parentUid = !empty($item['parent_kode']) ? ($allCoas[$item['parent_kode']] ?? null) : null;
            ChartOfAccount::where('kode', $item['kode'])->update([
                'parent_uid' => $parentUid,
            ]);
        }

        // 3. Cleanup & Remap legacy/deprecated CoAs
        $this->cleanupLegacyCoas($accounts);
    }

    private function cleanupLegacyCoas(array $officialAccounts): void
    {
        $tables = [
            'general_ledger' => 'chart_of_account_uid',
            'manual_journal_lines' => 'chart_of_account_uid',
            'cash_ledger' => 'chart_of_account_uid',
            'opening_balances' => 'chart_of_account_uid',
            'expense_categories' => 'chart_of_account_uid',
            'transaction_coa_mappings' => 'chart_of_account_uid',
            'asset_categories' => ['coa_asset_uid', 'coa_akumulasi_penyusutan_uid', 'coa_beban_penyusutan_uid'],
            'assets' => 'offset_coa_uid',
            'coa_counterpart_mappings' => ['coa_uid', 'counterpart_coa_uid'],
        ];

        // Map old deprecated codes to their new canonical equivalents
        $remap = [
            '3-1200' => '3-3200', // SHU Tahun Lalu
            '5-9200' => '5-6100', // Biaya Kekurangan Kas
            '5-9900' => '5-6300', // Biaya Lain-lain
        ];

        foreach ($remap as $oldKode => $newKode) {
            $oldCoa = ChartOfAccount::where('kode', $oldKode)->first();
            $newCoa = ChartOfAccount::where('kode', $newKode)->first();

            if ($oldCoa && $newCoa && $oldCoa->uid !== $newCoa->uid) {
                // Clear any parent references
                ChartOfAccount::where('parent_uid', $oldCoa->uid)->update(['parent_uid' => $newCoa->uid]);

                foreach ($tables as $table => $columns) {
                    $columnList = is_array($columns) ? $columns : [$columns];
                    foreach ($columnList as $column) {
                        DB::table($table)->where($column, $oldCoa->uid)->update([$column => $newCoa->uid]);
                    }
                }

                $oldCoa->delete();
            }
        }

        // Delete unreferenced deprecated CoAs (e.g. 5-9000, 5-9100, 5-9300, 3-4000)
        $officialKodes = array_column($officialAccounts, 'kode');
        $extraCoas = ChartOfAccount::whereNotIn('kode', $officialKodes)->get();

        foreach ($extraCoas as $extra) {
            $inUse = false;
            foreach ($tables as $table => $columns) {
                $columnList = is_array($columns) ? $columns : [$columns];
                foreach ($columnList as $column) {
                    if (DB::table($table)->where($column, $extra->uid)->exists()) {
                        $inUse = true;
                        break 2;
                    }
                }
            }

            if (!$inUse && ChartOfAccount::where('parent_uid', $extra->uid)->exists()) {
                $inUse = true;
            }

            if (!$inUse) {
                $extra->delete();
            }
        }
    }
}
