<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds a complete multistore demo: a central "Pusat" store and a branch
 * "Cabang" store, an admin assigned to both, and products with per-store
 * stock so the stock-transfer flow can be exercised end-to-end.
 *
 * Idempotent — safe to run repeatedly.
 *
 * Usage: php artisan db:seed --class=MultistoreDemoSeeder
 *        (or add to DatabaseSeeder for fresh installs)
 */
class MultistoreDemoSeeder extends Seeder
{
    public function run(): void
    {
        // ── Stores ──────────────────────────────────────────────────────
        // ponytail: lookup by nama (bukan uid eksplisit) supaya uid
        // auto-generate UUID via HasUuids; idempotent selama nama sama.
        $pusat = Store::firstOrCreate(
            ['nama' => 'Pusat'],
            ['is_active' => true, 'is_central' => true],
        );

        $cabang = Store::firstOrCreate(
            ['nama' => 'Cabang Jakarta'],
            ['is_active' => true, 'is_central' => false],
        );

        // ── Admin user (assigned to both stores) ────────────────────────
        $admin = User::firstOrCreate(
            ['username' => 'admin_multistore'],
            [
                'name' => 'Admin Multistore',
                'email' => 'admin.multistore@pos.com',
                'password' => Hash::make('password'),
                'status' => 'active',
                'store_uid' => $pusat->uid,
            ],
        );
        $admin->syncRoles(['admin']);
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);

        // ── Seed each store's ledger (COA, mappings, cash accounts) ─────
        /** @var StoreSeeder $storeSeeder */
        $storeSeeder = app(StoreSeeder::class);
        $storeSeeder->seed($pusat);
        $storeSeeder->seed($cabang);

        // ── Products (global) + per-store stock ─────────────────────────
        $products = [
            ['nama' => 'Kopi Sachet Kapal Api', 'merek' => 'Kapal Api', 'barcode' => '8990000000017', 'harga_beli' => 1200, 'harga_jual' => 1500],
            ['nama' => 'Mi Instan Goreng', 'merek' => 'Indomie', 'barcode' => '8990000000024', 'harga_beli' => 2800, 'harga_jual' => 3500],
            ['nama' => 'Air Mineral 600ml', 'merek' => 'Aqua', 'barcode' => '8990000000031', 'harga_beli' => 3000, 'harga_jual' => 4000],
            ['nama' => 'Gula Pasir 1kg', 'merek' => 'Gula Pasir', 'barcode' => '8990000000048', 'harga_beli' => 14000, 'harga_jual' => 16000],
            ['nama' => 'Minyak Goreng 1L', 'merek' => 'Bimoli', 'barcode' => '8990000000055', 'harga_beli' => 17000, 'harga_jual' => 20000],
            ['nama' => 'Teh Celup 25pcs', 'merek' => 'Sariwangi', 'barcode' => '8990000000062', 'harga_beli' => 5000, 'harga_jual' => 6500],
            ['nama' => 'Sabun Mandi 85g', 'merek' => 'Lifebuoy', 'barcode' => '8990000000079', 'harga_beli' => 3500, 'harga_jual' => 4500],
            ['nama' => 'Roti Tawar', 'merek' => 'Sari Roti', 'barcode' => '8990000000086', 'harga_beli' => 12000, 'harga_jual' => 15000],
        ];

        // Pusat has full stock, Cabang has partial / low stock
        $pusatStock = [100, 80, 60, 50, 40, 75, 90, 30];
        $cabangStock = [10, 5, 8, 0, 3, 12, 6, 0];

        foreach ($products as $i => $p) {
            $product = Product::firstOrCreate(
                ['barcode' => $p['barcode']],
                [
                    'nama' => $p['nama'],
                    'merek' => $p['merek'],
                    'stok' => 0, // multistore: actual stock lives in product_stores
                    'harga_beli' => $p['harga_beli'],
                    'harga_jual' => $p['harga_jual'],
                    'harga_beli_avg' => $p['harga_beli'],
                    'margin' => 0,
                    'status' => 'active',
                    'is_jasa' => false,
                ],
            );

            // ponytail: withoutGlobalScopes — StoreContext terakhir dibind ke Cabang
            // oleh StoreSeeder, sehingga global scope BelongsToStore akan memfilter
            // lookup ke store salah → updateOrCreate malah INSERT → unique violation
            // saat di-seed ulang.
            ProductStore::withoutGlobalScopes()->updateOrCreate(
                ['product_uid' => $product->uid, 'store_uid' => $pusat->uid],
                [
                    'stok' => $pusatStock[$i],
                    'harga_beli' => $p['harga_beli'],
                    'harga_jual' => $p['harga_jual'],
                    'harga_beli_avg' => $p['harga_beli'],
                    'margin' => 0,
                    'status' => 'active',
                ],
            );

            ProductStore::withoutGlobalScopes()->updateOrCreate(
                ['product_uid' => $product->uid, 'store_uid' => $cabang->uid],
                [
                    'stok' => $cabangStock[$i],
                    'harga_beli' => $p['harga_beli'],
                    'harga_jual' => $p['harga_jual'],
                    'harga_beli_avg' => $p['harga_beli'],
                    'margin' => 0,
                    'status' => 'active',
                ],
            );
        }

        $this->command->info("MultistoreDemoSeeder: Done.");
        $this->command->info("  Stores: Pusat ({$pusat->uid}), Cabang ({$cabang->uid})");
        $this->command->info("  Admin:  admin_multistore / password  (assigned to both stores)");
        $this->command->info("  Products: " . count($products) . " with per-store stock");
    }
}
