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

        $tree = [
            // ==========================================
            // 1. ASET (Asset)
            // ==========================================
            [
                'kode' => '1-0000', 'nama' => 'ASET', 'tipe' => 'asset', 'saldo_normal' => 'debit',
                'children' => [
                    // 1-1000 Aset Lancar
                    [
                        'kode' => '1-1000', 'nama' => 'Aset Lancar', 'tipe' => 'asset', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '1-1100', 'nama' => 'Kas', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-1200', 'nama' => 'Bank', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-1300', 'nama' => 'Piutang Usaha', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-1400', 'nama' => 'Persediaan Barang', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-1500', 'nama' => 'Perlengkapan Toko', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-1350', 'nama' => 'Mutasi Stok Antartoko', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 1-2000 Aset Tetap
                    [
                        'kode' => '1-2000', 'nama' => 'Aset Tetap', 'tipe' => 'asset', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '1-2100', 'nama' => 'Tanah', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-2200', 'nama' => 'Gedung & Bangunan', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-2290', 'nama' => 'Akumulasi Penyusutan Gedung', 'tipe' => 'asset', 'saldo_normal' => 'kredit'],
                            ['kode' => '1-2300', 'nama' => 'Peralatan & Inventaris', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-2390', 'nama' => 'Akumulasi Penyusutan Peralatan & Inventaris', 'tipe' => 'asset', 'saldo_normal' => 'kredit'],
                            ['kode' => '1-2400', 'nama' => 'Kendaraan Operasional', 'tipe' => 'asset', 'saldo_normal' => 'debit'],
                            ['kode' => '1-2490', 'nama' => 'Akumulasi Penyusutan Kendaraan', 'tipe' => 'asset', 'saldo_normal' => 'kredit'],
                        ]
                    ],
                ]
            ],

            // ==========================================
            // 2. KEWAJIBAN (Liability)
            // ==========================================
            [
                'kode' => '2-0000', 'nama' => 'KEWAJIBAN', 'tipe' => 'liability', 'saldo_normal' => 'kredit',
                'children' => [
                    // 2-1000 Kewajiban Jangka Pendek
                    [
                        'kode' => '2-1000', 'nama' => 'Kewajiban Jangka Pendek', 'tipe' => 'liability', 'saldo_normal' => 'kredit',
                        'children' => [
                            ['kode' => '2-1100', 'nama' => 'Hutang Usaha / Dagang', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                            ['kode' => '2-1150', 'nama' => 'Hutang Konsinyasi', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                            ['kode' => '2-1200', 'nama' => 'Hutang Gaji', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                            ['kode' => '2-1300', 'nama' => 'Hutang Pajak / PPN', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                            ['kode' => '2-1400', 'nama' => 'Beban Yang Masih Harus Dibayar', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                        ]
                    ],
                    // 2-2000 Kewajiban Jangka Panjang
                    [
                        'kode' => '2-2000', 'nama' => 'Kewajiban Jangka Panjang', 'tipe' => 'liability', 'saldo_normal' => 'kredit',
                        'children' => [
                            ['kode' => '2-2100', 'nama' => 'Hutang Bank Jangka Panjang', 'tipe' => 'liability', 'saldo_normal' => 'kredit'],
                        ]
                    ],
                ]
            ],

            // ==========================================
            // 3. EKUITAS (Equity)
            // ==========================================
            [
                'kode' => '3-0000', 'nama' => 'EKUITAS', 'tipe' => 'equity', 'saldo_normal' => 'kredit',
                'children' => [
                    ['kode' => '3-1000', 'nama' => 'Modal Pemilik', 'tipe' => 'equity', 'saldo_normal' => 'kredit'],
                    ['kode' => '3-2000', 'nama' => 'Prive / Penarikan Pemilik', 'tipe' => 'equity', 'saldo_normal' => 'debit'],
                    ['kode' => '3-3000', 'nama' => 'Laba Ditahan / SHU Tahun Lalu', 'tipe' => 'equity', 'saldo_normal' => 'kredit'],
                    ['kode' => '3-4000', 'nama' => 'Laba Tahun Berjalan', 'tipe' => 'equity', 'saldo_normal' => 'kredit'],
                ]
            ],

            // ==========================================
            // 4. PENDAPATAN (Revenue)
            // ==========================================
            [
                'kode' => '4-0000', 'nama' => 'PENDAPATAN', 'tipe' => 'revenue', 'saldo_normal' => 'kredit',
                'children' => [
                    // 4-1000 Pendapatan Usaha
                    [
                        'kode' => '4-1000', 'nama' => 'Pendapatan Usaha', 'tipe' => 'revenue', 'saldo_normal' => 'kredit',
                        'children' => [
                            ['kode' => '4-1100', 'nama' => 'Pendapatan Penjualan Barang', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                            ['kode' => '4-1200', 'nama' => 'Pendapatan Jasa / Layanan', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                            ['kode' => '4-1300', 'nama' => 'Diskon & Potongan Penjualan', 'tipe' => 'revenue', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 4-2000 Pendapatan Lain-Lain
                    [
                        'kode' => '4-2000', 'nama' => 'Pendapatan Lain-Lain', 'tipe' => 'revenue', 'saldo_normal' => 'kredit',
                        'children' => [
                            ['kode' => '4-2100', 'nama' => 'Pendapatan Bunga & Bagi Hasil', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                            ['kode' => '4-2200', 'nama' => 'Pendapatan Selisih Stok (Surplus)', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                            ['kode' => '4-2300', 'nama' => 'Pendapatan Kelebihan Kas (Overage)', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                            ['kode' => '4-2900', 'nama' => 'Pendapatan Non-Operasional Lainnya', 'tipe' => 'revenue', 'saldo_normal' => 'kredit'],
                        ]
                    ],
                ]
            ],

            // ==========================================
            // 5. BEBAN (Expense)
            // ==========================================
            [
                'kode' => '5-0000', 'nama' => 'BEBAN', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                'children' => [
                    // 5-1000 Harga Pokok Penjualan
                    [
                        'kode' => '5-1000', 'nama' => 'Harga Pokok Penjualan (HPP)', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '5-1100', 'nama' => 'HPP Penjualan Barang', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-1200', 'nama' => 'HPP Jasa / Biaya Langsung', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-1300', 'nama' => 'Beban Selisih Stok (Kerugian/Loss)', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 5-2000 Beban Gaji & Karyawan
                    [
                        'kode' => '5-2000', 'nama' => 'Beban Gaji & Karyawan', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '5-2100', 'nama' => 'Beban Gaji Pokok & Tunjangan', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-2200', 'nama' => 'Beban Bonus & Komisi Sales', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-2300', 'nama' => 'Beban Konsumsi & Kesejahteraan Karyawan', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 5-3000 Beban Operasional Toko
                    [
                        'kode' => '5-3000', 'nama' => 'Beban Operasional Toko', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '5-3100', 'nama' => 'Beban Operasional Umum', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3200', 'nama' => 'Beban Listrik, Air & Internet', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3300', 'nama' => 'Beban Sewa Tempat / Bangunan', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3400', 'nama' => 'Beban Perlengkapan & ATK Toko', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3500', 'nama' => 'Beban Pemeliharaan & Perbaikan Asset', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3600', 'nama' => 'Beban Transportasi & Kurir / Logistik', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-3700', 'nama' => 'Beban Pemasaran & Promosi', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 5-4000 Beban Penyusutan (Depresiasi)
                    [
                        'kode' => '5-4000', 'nama' => 'Beban Penyusutan (Depresiasi)', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '5-4100', 'nama' => 'Beban Penyusutan Gedung', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-4200', 'nama' => 'Beban Penyusutan Peralatan & Inventaris', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-4300', 'nama' => 'Beban Penyusutan Kendaraan', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                        ]
                    ],
                    // 5-9000 Beban Lain-Lain / Non-Operasional
                    [
                        'kode' => '5-9000', 'nama' => 'Beban Lain-Lain & Non-Operasional', 'tipe' => 'expense', 'saldo_normal' => 'debit',
                        'children' => [
                            ['kode' => '5-9100', 'nama' => 'Beban Administrasi Bank & EDC', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-9200', 'nama' => 'Beban Kekurangan Kas (Shortage)', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-9300', 'nama' => 'Beban Pajak Penghasilan', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                            ['kode' => '5-9900', 'nama' => 'Beban Lain-Lain', 'tipe' => 'expense', 'saldo_normal' => 'debit'],
                        ]
                    ],
                ]
            ],
        ];

        $this->seedRecursive($tree, null, $storeUid);
    }

    private function seedRecursive(array $nodes, ?string $parentUid, ?string $storeUid): void
    {
        foreach ($nodes as $node) {
            $children = $node['children'] ?? [];
            unset($node['children']);

            $node['parent_uid'] = $parentUid;

            $search = ['kode' => $node['kode']];
            if ($storeUid !== null) {
                $search['store_uid'] = $storeUid;
            }
            $nodeData = array_merge($node, ['store_uid' => $storeUid]);
            $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                $search,
                $nodeData
            );

            // Make sure parent_uid and store_uid are synced
            $changed = false;
            if ($coa->parent_uid !== $parentUid) {
                $coa->parent_uid = $parentUid;
                $changed = true;
            }
            if ($storeUid !== null && $coa->store_uid !== $storeUid) {
                $coa->store_uid = $storeUid;
                $changed = true;
            }

            if ($changed) {
                $coa->saveQuietly();
            }

            if (!empty($children)) {
                $this->seedRecursive($children, $coa->uid, $storeUid);
            }
        }
    }
}