<?php

namespace Database\Seeders;

use App\Models\CashDrawer;
use App\Models\Product;
use App\Models\User;
use App\Models\AppSetting;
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
            ChartOfAccountSeeder::class,
        ]);

        CashDrawer::firstOrCreate(
            ['nama' => 'Laci Kasir Utama'],
            ['store_uid' => 'default', 'saldo' => 0],
        );

        $register = \App\Models\CashAccount::firstOrCreate([
            'tipe' => 'register',
        ], [
            'nama' => 'Kas Kasir',
            'saldo' => 0,
        ]);

        $main = \App\Models\CashAccount::firstOrCreate([
            'tipe' => 'cash',
        ], [
            'nama' => 'Kas Utama',
            'saldo' => 0,
        ]);

        $bank = \App\Models\CashAccount::firstOrCreate([
            'tipe' => 'bank',
        ], [
            'nama' => 'Saldo Bank',
            'saldo' => 0,
        ]);

        AppSetting::setValue(AppSetting::CASH_ACCOUNT_REGISTER_UID, $register->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_REGISTER_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_MAIN_UID, $main->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_MAIN_UID]);
        AppSetting::setValue(AppSetting::CASH_ACCOUNT_BANK_UID, $bank->uid, AppSetting::cashAccountSettings()[AppSetting::CASH_ACCOUNT_BANK_UID]);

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
