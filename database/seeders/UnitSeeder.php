<?php

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class UnitSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $units = [
            // Kuantitas / Pieces
            ['nama' => 'Pieces / Buah', 'simbol' => 'Pcs', 'tipe' => 'kuantitas', 'deskripsi' => 'Satuan hitung per potong barang'],
            ['nama' => 'Lusin (12 Pcs)', 'simbol' => 'Lusin', 'tipe' => 'kuantitas', 'deskripsi' => 'Paket isi 12 potong barang'],
            ['nama' => 'Kodi (20 Pcs)', 'simbol' => 'Kodi', 'tipe' => 'kuantitas', 'deskripsi' => 'Paket isi 20 potong pakaian/kain'],
            ['nama' => 'Gross (144 Pcs)', 'simbol' => 'Gross', 'tipe' => 'kuantitas', 'deskripsi' => 'Paket isi 144 pcs (12 lusin) kancing/aksesoris'],
            ['nama' => 'Set / Paket', 'simbol' => 'Set', 'tipe' => 'kuantitas', 'deskripsi' => 'Set kombinasi (misal kancing snap + hangtag)'],
            ['nama' => 'Box / Dus', 'simbol' => 'Box', 'tipe' => 'kuantitas', 'deskripsi' => 'Kemasan kotak / kardus'],
            ['nama' => 'Pack / Bungkus', 'simbol' => 'Pack', 'tipe' => 'kuantitas', 'deskripsi' => 'Kemasan kantong / bungkus'],
            ['nama' => 'Rim (500 Lembar)', 'simbol' => 'Rim', 'tipe' => 'kuantitas', 'deskripsi' => 'Kertas / label 500 lembar'],

            // Berat
            ['nama' => 'Kilogram', 'simbol' => 'Kg', 'tipe' => 'berat', 'deskripsi' => 'Satuan berat standar timbangan kain roll & rib'],
            ['nama' => 'Gram', 'simbol' => 'Gr', 'tipe' => 'berat', 'deskripsi' => 'Satuan berat gramasi kecil per potong kaos'],

            // Panjang / Kain
            ['nama' => 'Meter', 'simbol' => 'M', 'tipe' => 'panjang', 'deskripsi' => 'Panjang kain atau renda'],
            ['nama' => 'Yard', 'simbol' => 'Yd', 'tipe' => 'panjang', 'deskripsi' => 'Panjang kain tekstil impor / taslan / furing (0.9144 meter)'],
            ['nama' => 'Centimeter', 'simbol' => 'Cm', 'tipe' => 'panjang', 'deskripsi' => 'Panjang pita / elastis'],

            // Tekstil & Benang Khusus
            ['nama' => 'Cone / Kelos', 'simbol' => 'Cone', 'tipe' => 'lainnya', 'deskripsi' => 'Gulungan benang jahit / obras besar'],
            ['nama' => 'Roll / Gulungan', 'simbol' => 'Roll', 'tipe' => 'lainnya', 'deskripsi' => '1 gulung kain utuh atau plastik packaging'],
        ];

        foreach ($units as $u) {
            Unit::firstOrCreate(
                ['simbol' => $u['simbol']],
                [
                    'uid' => (string) Str::uuid(),
                    'nama' => $u['nama'],
                    'tipe' => $u['tipe'],
                    'deskripsi' => $u['deskripsi'],
                ]
            );
        }
    }
}
