<?php

namespace Database\Seeders;

use App\Models\BomComponentType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class BomComponentTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $types = [
            // Konveksi / Garment / Tekstil
            [
                'kode' => 'kain_utama',
                'nama' => 'Bahan Baku Utama / Kain Pola',
                'kategori_bisnis' => 'konveksi',
                'is_main_driver' => true,
                'deskripsi' => 'Kain utama badan & pola (menjadi driver bobot alokasi biaya HPP multi-ukuran)',
            ],
            [
                'kode' => 'rib',
                'nama' => 'Rib / Kerah / Manset Rajut',
                'kategori_bisnis' => 'konveksi',
                'is_main_driver' => false,
                'deskripsi' => 'Komponen rib leher atau kerah rajut matching',
            ],
            [
                'kode' => 'furing',
                'nama' => 'Furing / Lapisan Dalam',
                'kategori_bisnis' => 'konveksi',
                'is_main_driver' => false,
                'deskripsi' => 'Kain lapisan dalam jaket/jas/parka',
            ],
            [
                'kode' => 'aksesoris_flat',
                'nama' => 'Aksesoris / Label / Hangtag',
                'kategori_bisnis' => 'konveksi',
                'is_main_driver' => false,
                'deskripsi' => 'Aksesoris flat per unit (label satin, size tag, hangtag, polybag)',
            ],
            [
                'kode' => 'hardware',
                'nama' => 'Hardware (Zipper / Kancing / Stopper)',
                'kategori_bisnis' => 'konveksi',
                'is_main_driver' => false,
                'deskripsi' => 'Hardware logam/plastik (resleting, stopper tali, kancing snap)',
            ],

            // F&B / Restoran / Bakery
            [
                'kode' => 'bahan_dasar_fnb',
                'nama' => 'Bahan Pokok Masakan / Adonan',
                'kategori_bisnis' => 'fnb',
                'is_main_driver' => true,
                'deskripsi' => 'Bahan dasar utama (beras, tepung terigu, daging, kopi biji)',
            ],
            [
                'kode' => 'bumbu_perasa',
                'nama' => 'Bumbu / Sirup / Topping',
                'kategori_bisnis' => 'fnb',
                'is_main_driver' => false,
                'deskripsi' => 'Bahan pelengkap rasa (gula, saus, bumbu, sirup rasa)',
            ],
            [
                'kode' => 'kemasan_fnb',
                'nama' => 'Kemasan / Cup / Box Makanan',
                'kategori_bisnis' => 'fnb',
                'is_main_driver' => false,
                'deskripsi' => 'Cup plastik, tutup lid, kotak bento, kantong takeaway',
            ],

            // Percetakan / Printing / Sablon
            [
                'kode' => 'kertas_media',
                'nama' => 'Media Cetak / Kertas / Banner',
                'kategori_bisnis' => 'percetakan',
                'is_main_driver' => true,
                'deskripsi' => 'Bahan dasar cetak (art paper, stiker vinyl, flexi banner)',
            ],
            [
                'kode' => 'tinta_toner',
                'nama' => 'Tinta / Toner / Pasta Sablon',
                'kategori_bisnis' => 'percetakan',
                'is_main_driver' => false,
                'deskripsi' => 'Tinta DTF, pasta sablon plastisol, toner printer',
            ],
            [
                'kode' => 'finishing_cetak',
                'nama' => 'Finishing Cetak (Laminasi / Jilid)',
                'kategori_bisnis' => 'percetakan',
                'is_main_driver' => false,
                'deskripsi' => 'Plastik laminasi doff/glossy, spiral kawat, lem jilid',
            ],

            // Manufaktur & Perakitan Umum (Assembly)
            [
                'kode' => 'komponen_utama',
                'nama' => 'Komponen Inti / Rangka',
                'kategori_bisnis' => 'manufaktur',
                'is_main_driver' => true,
                'deskripsi' => 'Part utama produk assembly (rangka mesin, PCB board, bodi)',
            ],
            [
                'kode' => 'komponen_penolong',
                'nama' => 'Komponen Penolong / Baut / Perekat',
                'kategori_bisnis' => 'manufaktur',
                'is_main_driver' => false,
                'deskripsi' => 'Baut, mur, kabel ties, perekat industri',
            ],
            [
                'kode' => 'kemasan_master',
                'nama' => 'Kemasan Master / Packaging Box',
                'kategori_bisnis' => 'general',
                'is_main_driver' => false,
                'deskripsi' => 'Dus luar, bubble wrap, lakban, segel garansi',
            ],
            [
                'kode' => 'lainnya',
                'nama' => 'Lain-lain / Kustom',
                'kategori_bisnis' => 'general',
                'is_main_driver' => false,
                'deskripsi' => 'Tipe komponen fleksibel lainnya',
            ],
        ];

        foreach ($types as $t) {
            BomComponentType::firstOrCreate(
                ['kode' => $t['kode']],
                [
                    'uid' => (string) Str::uuid(),
                    'nama' => $t['nama'],
                    'kategori_bisnis' => $t['kategori_bisnis'],
                    'is_main_driver' => $t['is_main_driver'],
                    'deskripsi' => $t['deskripsi'],
                ]
            );
        }
    }
}
