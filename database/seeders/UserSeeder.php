<?php

namespace Database\Seeders;

use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // ponytail: the default store must exist before users are linked to it
        // via user_stores (the middleware resolves a user's stores from that
        // pivot). The backfill migration runs at migrate time, before users
        // exist, so the seeder owns store + pivot creation. Lookup by nama
        // (bukan uid '1') supaya uid auto-generate UUID via HasUuids.
        $store = Store::firstOrCreate(['nama' => 'Toko Utama'], [
            'is_active' => true,
        ]);

        $users = [
            ['username' => 'admin_pos', 'name' => 'Admin POS', 'email' => 'admin@pos.com', 'role' => 'admin'],
            ['username' => 'cashier_budi', 'name' => 'Cashier Budi', 'email' => 'budi@pos.com', 'role' => 'kasir'],
            ['username' => 'manager_store', 'name' => 'Manager Store', 'email' => 'manager@pos.com', 'role' => 'manajer_toko'],
            ['username' => 'spv_pos', 'name' => 'Supervisor POS', 'email' => 'supervisor@pos.com', 'role' => 'supervisor'],
        ];

        foreach ($users as $u) {
            $user = User::firstOrCreate(
                ['username' => $u['username']],
                [
                    'name' => $u['name'],
                    'email' => $u['email'],
                    'password' => Hash::make('password'),
                    'status' => 'active',
                    'store_uid' => $store->uid,
                ]
            );
            $user->syncRoles([$u['role']]);
            $user->stores()->syncWithoutDetaching([$store->uid]);
        }
    }
}
