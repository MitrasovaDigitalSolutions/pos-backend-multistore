<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,
            UserSeeder::class,
            MemberSeeder::class,
        ]);

        \App\Models\CashAccount::updateOrCreate(['uid' => '00000000-0000-0000-0000-000000000001'], [
            'nama' => 'Kas Kasir',
            'tipe' => 'register',
            'saldo' => 0,
        ]);

        \App\Models\CashAccount::updateOrCreate(['uid' => '00000000-0000-0000-0000-000000000002'], [
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 0,
        ]);

        \App\Models\CashAccount::updateOrCreate(['uid' => '00000000-0000-0000-0000-000000000003'], [
            'nama' => 'Saldo Bank',
            'tipe' => 'bank',
            'saldo' => 0,
        ]);

        collect([
            ['nama' => 'Kopi Sachet', 'merek' => 'Kapal Api', 'barcode' => '8991234560012', 'stok' => 40, 'harga' => 1500, 'is_jasa' => false],
            ['nama' => 'Mi Instan Goreng', 'merek' => 'Indomie', 'barcode' => '8991234560029', 'stok' => 30, 'harga' => 3500, 'is_jasa' => false],
            ['nama' => 'Air Mineral 600ml', 'merek' => 'Aqua', 'barcode' => '8991234560036', 'stok' => 24, 'harga' => 4000, 'is_jasa' => false],
            ['nama' => 'Jasa Spooring & Balancing', 'merek' => null, 'barcode' => '8991234560043', 'stok' => 0, 'harga' => 150000, 'is_jasa' => true],
        ])->each(function (array $product): void {
            Product::query()->updateOrCreate([
                'barcode' => $product['barcode'],
            ], [
                'nama' => $product['nama'],
                'merek' => $product['merek'],
                'stok' => $product['stok'],
                'harga' => $product['harga'],
                'is_jasa' => $product['is_jasa'] ?? false,
            ]);
        });
    }
}
