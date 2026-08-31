<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use App\Support\StoreContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        // ponytail: WithoutModelEvents disables the BelongsToStore creating
        // stamp during seeding, so stamp store_uid explicitly when a store
        // context is bound (per-store seeding); null keeps legacy global rows.
        $storeUid = App::bound(StoreContext::class) ? App::make(StoreContext::class)->uid() : null;

        $accounts = [
            // AKTIVA (Asset)
            ['kode' => '1-0000', 'nama' => 'AKTIVA', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1000', 'nama' => 'Kas', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1100', 'nama' => 'Bank', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1200', 'nama' => 'Piutang Usaha', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1300', 'nama' => 'Persediaan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1350', 'nama' => 'Mutasi Stok Antartoko', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1400', 'nama' => 'Perlengkapan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1500', 'nama' => 'Peralatan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1590', 'nama' => 'Akumulasi Penyusutan Peralatan', 'tipe' => 'asset', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '1-1600', 'nama' => 'Kendaraan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1690', 'nama' => 'Akumulasi Penyusutan Kendaraan', 'tipe' => 'asset', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // KEWAJIBAN (Liability)
            ['kode' => '2-0000', 'nama' => 'KEWAJIBAN', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '2-1000', 'nama' => 'Hutang Usaha', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '2-1100', 'nama' => 'Hutang Pajak', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '2-1200', 'nama' => 'Hutang Gaji', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '2-1150', 'nama' => 'Hutang Konsinyasi', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '2-1400', 'nama' => 'PPN Penjualan', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // EKUITAS (Equity)
            ['kode' => '3-0000', 'nama' => 'EKUITAS', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1000', 'nama' => 'Modal', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1100', 'nama' => 'Prive', 'tipe' => 'equity', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '3-1200', 'nama' => 'SHU Tahun Lalu', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1300', 'nama' => 'Ikhtisar Laba Rugi', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // PENDAPATAN (Revenue)
            ['kode' => '4-0000', 'nama' => 'PENDAPATAN', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1000', 'nama' => 'Pendapatan Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1100', 'nama' => 'Pendapatan Jasa', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1200', 'nama' => 'Pendapatan Lain-lain', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1300', 'nama' => 'Diskon Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1400', 'nama' => 'Pendapatan Selisih Persediaan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1500', 'nama' => 'Pendapatan Selisih Kas', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // BEBAN (Expense)
            ['kode' => '5-0000', 'nama' => 'BEBAN', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1000', 'nama' => 'Beban Operasional', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1100', 'nama' => 'Beban Gaji', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1200', 'nama' => 'Beban Listrik & Air', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1300', 'nama' => 'Beban Sewa', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1400', 'nama' => 'Beban Penyusutan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1500', 'nama' => 'Beban Pajak', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1600', 'nama' => 'Beban Administrasi', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1700', 'nama' => 'Beban Lain-lain', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1800', 'nama' => 'Beban Pembelian', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-1900', 'nama' => 'Beban Selisih Persediaan', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '5-2000', 'nama' => 'Beban Kekurangan Kas', 'tipe' => 'expense', 'saldo_normal' => 'debit', 'parent_uid' => null],
        ];

        foreach ($accounts as $account) {
            $coa = ChartOfAccount::firstOrCreate(
                ['kode' => $account['kode']],
                $account
            );

            if ($storeUid !== null && $coa->store_uid !== $storeUid) {
                $coa->store_uid = $storeUid;
                $coa->saveQuietly();
            }
        }
    }
}