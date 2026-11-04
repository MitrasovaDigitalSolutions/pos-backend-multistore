<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Prescription;
use App\Models\PrescriptionIngredient;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductStore;
use App\Models\ProductUnitConversion;
use App\Models\Store;
use App\Models\Supplier;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PharmacyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $store = Store::first() ?? Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Apotek Sehat Sentosa',
            'is_active' => true,
            'is_central' => true,
        ]);

        // 1. Categories
        $catObatBebas = Category::firstOrCreate(['nama' => 'Obat Bebas & OTC']);
        $catObatKeras = Category::firstOrCreate(['nama' => 'Obat Keras & Antibiotik']);
        $catAlkes = Category::firstOrCreate(['nama' => 'Alat Kesehatan & Suplemen']);
        $catBahanRacik = Category::firstOrCreate(['nama' => 'Bahan Baku Racikan']);

        // 2. Supplier PBF
        $supplierKimiaFarma = Supplier::firstOrCreate(
            ['nama' => 'PT Kimia Farma Trading & Distribution'],
            ['nomor_telepon' => '021-3847755', 'alamat' => 'Jl. Budi Utomo No. 1, Jakarta Pusat']
        );
        $supplierAnugerah = Supplier::firstOrCreate(
            ['nama' => 'PT Anugerah Pharmindo Lestari (APL)'],
            ['nomor_telepon' => '021-8370900', 'alamat' => 'Jl. Mega Kuningan Barat, Jakarta Selatan']
        );

        // 3. Products Master (Obat Paten, OTC, dan Bahan Racik)
        $productsData = [
            [
                'nama' => 'Paracetamol 500mg Tablet',
                'merek' => 'Kimia Farma',
                'barcode' => '8991001000011',
                'category_uid' => $catBahanRacik->uid,
                'harga_beli' => 450,
                'harga_jual' => 800,
                'stok' => 500,
                'batches' => [
                    ['batch_number' => 'BTH-PCT-202701', 'expired_date' => '2027-01-20', 'qty' => 200],
                    ['batch_number' => 'BTH-PCT-202708', 'expired_date' => '2027-08-15', 'qty' => 300],
                ],
                'units' => [
                    ['unit_name' => 'Strip', 'multiplier' => 10, 'selling_price' => 7500],
                    ['unit_name' => 'Box', 'multiplier' => 100, 'selling_price' => 70000],
                ],
            ],
            [
                'nama' => 'Amoxicillin 500mg Kaplet',
                'merek' => 'Bernofarm',
                'barcode' => '8991001000028',
                'category_uid' => $catObatKeras->uid,
                'harga_beli' => 800,
                'harga_jual' => 1500,
                'stok' => 250,
                'batches' => [
                    ['batch_number' => 'BTH-AMX-202612', 'expired_date' => '2026-12-31', 'qty' => 100],
                    ['batch_number' => 'BTH-AMX-202706', 'expired_date' => '2027-06-25', 'qty' => 150],
                ],
                'units' => [
                    ['unit_name' => 'Strip', 'multiplier' => 10, 'selling_price' => 14000],
                ],
            ],
            [
                'nama' => 'CTM 4mg Tablet',
                'merek' => 'PIM Pharmaceuticals',
                'barcode' => '8991001000035',
                'category_uid' => $catBahanRacik->uid,
                'harga_beli' => 150,
                'harga_jual' => 300,
                'stok' => 400,
                'batches' => [
                    ['batch_number' => 'BTH-CTM-202705', 'expired_date' => '2027-05-10', 'qty' => 400],
                ],
                'units' => [
                    ['unit_name' => 'Strip', 'multiplier' => 12, 'selling_price' => 3000],
                ],
            ],
            [
                'nama' => 'Dexamethasone 0.5mg Tablet',
                'merek' => 'Kimia Farma',
                'barcode' => '8991001000042',
                'category_uid' => $catBahanRacik->uid,
                'harga_beli' => 200,
                'harga_jual' => 400,
                'stok' => 300,
                'batches' => [
                    ['batch_number' => 'BTH-DEX-202703', 'expired_date' => '2027-03-20', 'qty' => 300],
                ],
                'units' => [],
            ],
            [
                'nama' => 'Ambroxol 30mg Tablet',
                'merek' => 'Novell',
                'barcode' => '8991001000059',
                'category_uid' => $catBahanRacik->uid,
                'harga_beli' => 350,
                'harga_jual' => 700,
                'stok' => 200,
                'batches' => [
                    ['batch_number' => 'BTH-AMB-202711', 'expired_date' => '2027-11-12', 'qty' => 200],
                ],
                'units' => [],
            ],
            [
                'nama' => 'Sanmol Forte Sirup 60ml',
                'merek' => 'Sanbe Farma',
                'barcode' => '8991001000066',
                'category_uid' => $catObatBebas->uid,
                'harga_beli' => 32000,
                'harga_jual' => 40000,
                'stok' => 30,
                'batches' => [
                    ['batch_number' => 'BTH-SNM-202709', 'expired_date' => '2027-09-30', 'qty' => 30],
                ],
                'units' => [],
            ],
            [
                'nama' => 'Tolak Angin Cair Box (12 Sachet)',
                'merek' => 'Sidomuncul',
                'barcode' => '8991001000073',
                'category_uid' => $catObatBebas->uid,
                'harga_beli' => 38000,
                'harga_jual' => 48000,
                'stok' => 40,
                'batches' => [
                    ['batch_number' => 'BTH-TLA-202801', 'expired_date' => '2028-01-10', 'qty' => 40],
                ],
                'units' => [
                    ['unit_name' => 'Sachet', 'multiplier' => 0.0833, 'selling_price' => 4500],
                ],
            ],
            [
                'nama' => 'Betadine Antiseptic Solution 30ml',
                'merek' => 'Mundipharma',
                'barcode' => '8991001000080',
                'category_uid' => $catAlkes->uid,
                'harga_beli' => 22000,
                'harga_jual' => 28000,
                'stok' => 25,
                'batches' => [
                    ['batch_number' => 'BTH-BTD-202804', 'expired_date' => '2028-04-18', 'qty' => 25],
                ],
                'units' => [],
            ],
            [
                'nama' => 'Masker Medis 3 Ply (Box 50 Pcs)',
                'merek' => 'Sensi',
                'barcode' => '8991001000097',
                'category_uid' => $catAlkes->uid,
                'harga_beli' => 25000,
                'harga_jual' => 35000,
                'stok' => 60,
                'batches' => [
                    ['batch_number' => 'BTH-MSK-202901', 'expired_date' => '2029-01-01', 'qty' => 60],
                ],
                'units' => [],
            ],
            [
                'nama' => 'Vitamin C 500mg Tablet IPI (Pot 45 Tablet)',
                'merek' => 'Supra Ferbindo Farma',
                'barcode' => '8991001000103',
                'category_uid' => $catAlkes->uid,
                'harga_beli' => 7000,
                'harga_jual' => 10000,
                'stok' => 50,
                'batches' => [
                    ['batch_number' => 'BTH-VIC-202710', 'expired_date' => '2027-10-05', 'qty' => 50],
                ],
                'units' => [],
            ],
        ];

        $createdProducts = [];

        foreach ($productsData as $data) {
            $product = Product::updateOrCreate(
                ['barcode' => $data['barcode']],
                [
                    'nama' => $data['nama'],
                    'merek' => $data['merek'],
                    'category_uid' => $data['category_uid'],
                    'harga_beli' => $data['harga_beli'],
                    'harga_jual' => $data['harga_jual'],
                    'stok' => $data['stok'],
                    'status' => 'active',
                    'is_jasa' => false,
                    'is_raw_material' => false,
                ]
            );

            // Product Store mapping
            ProductStore::updateOrCreate(
                ['store_uid' => $store->uid, 'product_uid' => $product->uid],
                [
                    'stok' => $data['stok'],
                    'harga_beli' => $data['harga_beli'],
                    'harga_jual' => $data['harga_jual'],
                ]
            );

            // Batches FEFO
            foreach ($data['batches'] as $b) {
                ProductBatch::updateOrCreate(
                    [
                        'store_uid' => $store->uid,
                        'product_uid' => $product->uid,
                        'expired_date' => $b['expired_date'],
                    ],
                    [
                        'batch_number' => $b['batch_number'],
                        'initial_stock' => $b['qty'],
                        'current_stock' => $b['qty'],
                        'buy_price' => $data['harga_beli'],
                        'status' => 'active',
                    ]
                );
            }

            // Unit conversions
            foreach ($data['units'] as $u) {
                ProductUnitConversion::updateOrCreate(
                    ['product_uid' => $product->uid, 'unit_name' => $u['unit_name']],
                    [
                        'multiplier' => $u['multiplier'],
                        'selling_price' => $u['selling_price'],
                    ]
                );
            }

            $createdProducts[$data['barcode']] = $product;
        }

        // 4. Master Template Resep Racikan Populer di Kasir
        $pct = $createdProducts['8991001000011'] ?? null;
        $ctm = $createdProducts['8991001000035'] ?? null;
        $dex = $createdProducts['8991001000042'] ?? null;
        $amb = $createdProducts['8991001000059'] ?? null;

        if ($pct && $ctm && $dex && $amb) {
            // Template 1: Puyer Batuk Pilek & Flu Anak
            $puyerFlu = Prescription::updateOrCreate(
                [
                    'store_uid' => $store->uid,
                    'nama_racikan' => 'Puyer Batuk Pilek & Flu Anak',
                ],
                [
                    'jenis_racikan' => 'puyer',
                    'aturan_pakai' => '3x1 bungkus sesudah makan',
                    'tuslah_fee' => 5000,
                    'embalase_fee' => 2000,
                ]
            );

            $puyerFlu->ingredients()->delete();
            $puyerFlu->ingredients()->createMany([
                [
                    'product_uid' => $pct->uid,
                    'nama_produk' => $pct->nama,
                    'kuantitas' => 0.5,
                    'dosis' => '250mg per bungkus',
                ],
                [
                    'product_uid' => $ctm->uid,
                    'nama_produk' => $ctm->nama,
                    'kuantitas' => 0.5,
                    'dosis' => '2mg per bungkus',
                ],
                [
                    'product_uid' => $amb->uid,
                    'nama_produk' => $amb->nama,
                    'kuantitas' => 0.33,
                    'dosis' => '10mg per bungkus',
                ],
            ]);

            // Template 2: Puyer Demam & Radang Tenggorokan
            $puyerDemam = Prescription::updateOrCreate(
                [
                    'store_uid' => $store->uid,
                    'nama_racikan' => 'Puyer Demam & Radang Tenggorokan',
                ],
                [
                    'jenis_racikan' => 'puyer',
                    'aturan_pakai' => '3x1 bungkus bila demam',
                    'tuslah_fee' => 5000,
                    'embalase_fee' => 2000,
                ]
            );

            $puyerDemam->ingredients()->delete();
            $puyerDemam->ingredients()->createMany([
                [
                    'product_uid' => $pct->uid,
                    'nama_produk' => $pct->nama,
                    'kuantitas' => 0.75,
                    'dosis' => '375mg per bungkus',
                ],
                [
                    'product_uid' => $dex->uid,
                    'nama_produk' => $dex->nama,
                    'kuantitas' => 0.5,
                    'dosis' => '0.25mg per bungkus',
                ],
            ]);

            // Template 3: Kapsul Alergi & Gatal Dewasa
            $kapsulAlergi = Prescription::updateOrCreate(
                [
                    'store_uid' => $store->uid,
                    'nama_racikan' => 'Kapsul Alergi & Gatal Dewasa',
                ],
                [
                    'jenis_racikan' => 'kapsul',
                    'aturan_pakai' => '2x1 kapsul sebelum tidur',
                    'tuslah_fee' => 7000,
                    'embalase_fee' => 3000,
                ]
            );

            $kapsulAlergi->ingredients()->delete();
            $kapsulAlergi->ingredients()->createMany([
                [
                    'product_uid' => $ctm->uid,
                    'nama_produk' => $ctm->nama,
                    'kuantitas' => 1.0,
                    'dosis' => '4mg per kapsul',
                ],
                [
                    'product_uid' => $dex->uid,
                    'nama_produk' => $dex->nama,
                    'kuantitas' => 1.0,
                    'dosis' => '0.5mg per kapsul',
                ],
            ]);
        }
    }
}
