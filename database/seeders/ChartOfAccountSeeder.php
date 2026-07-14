<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use Illuminate\Database\Seeder;

class ChartOfAccountSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            // AKTIVA (Asset)
            ['kode' => '1-0000', 'nama' => 'AKTIVA', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1000', 'nama' => 'Kas', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1100', 'nama' => 'Bank', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1200', 'nama' => 'Piutang Usaha', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '1-1300', 'nama' => 'Persediaan', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null],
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
            ['kode' => '2-1400', 'nama' => 'PPN Penjualan', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // EKUITAS (Equity)
            ['kode' => '3-0000', 'nama' => 'EKUITAS', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1000', 'nama' => 'Modal', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1100', 'nama' => 'Prive', 'tipe' => 'equity', 'saldo_normal' => 'debit', 'parent_uid' => null],
            ['kode' => '3-1200', 'nama' => 'Laba Ditahan', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '3-1300', 'nama' => 'Ikhtisar Laba Rugi', 'tipe' => 'equity', 'saldo_normal' => 'kredit', 'parent_uid' => null],

            // PENDAPATAN (Revenue)
            ['kode' => '4-0000', 'nama' => 'PENDAPATAN', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1000', 'nama' => 'Pendapatan Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1100', 'nama' => 'Pendapatan Jasa', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],
            ['kode' => '4-1200', 'nama' => 'Pendapatan Lain-lain', 'tipe' => 'revenue', 'saldo_normal' => 'kredit', 'parent_uid' => null],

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
        ];

        foreach ($accounts as $account) {
            ChartOfAccount::firstOrCreate(
                ['kode' => $account['kode']],
                $account
            );
        }
    }
}