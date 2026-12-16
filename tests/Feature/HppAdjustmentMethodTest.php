<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Store;
use App\Models\User;
use App\Services\LedgerPostingService;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class HppAdjustmentMethodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        app(LedgerPostingService::class)->clearCaches();
    }

    protected function tearDown(): void
    {
        Config::set('multistore.enabled', false);
        parent::tearDown();
    }

    public function test_sale_cogs_follows_hpp_adjustment_method_latest_vs_average(): void
    {
        CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);
        CashAccount::create(['uid' => 3, 'nama' => 'Kas Bank', 'tipe' => 'bank', 'saldo' => 0]);

        AppSetting::create(['key' => AppSetting::CASH_ACCOUNT_REGISTER_UID, 'value' => 1]);
        AppSetting::create(['key' => AppSetting::CASH_ACCOUNT_MAIN_UID, 'value' => 2]);
        AppSetting::create(['key' => AppSetting::CASH_ACCOUNT_BANK_UID, 'value' => 3]);

        $admin = User::create([
            'name' => 'Admin Konveksi',
            'username' => 'admin_hpp_sale',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $admin->assignRole('admin');

        $kaos = Product::create([
            'nama' => 'Kaos Combed 24s Maroon - Size L',
            'barcode' => 'KAOS-L-001',
            'stok' => 10,
            'harga_beli' => 38000,      // HPP batch terakhir (latest)
            'harga_beli_avg' => 35500,  // Moving weighted average
            'harga_jual' => 55000,
            'status' => 'active',
        ]);

        // Case A: mode 'latest' (default)
        AppSetting::setValue(AppSetting::HPP_ADJUSTMENT_METHOD, 'latest');

        $resLatest = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 110000,
                'items' => [
                    ['product_uid' => $kaos->uid, 'quantity' => 2],
                ],
            ]);

        $resLatest->assertCreated();
        $saleUidLatest = $resLatest->json('data.uid');

        $this->assertDatabaseHas('sale_items', [
            'sale_uid' => $saleUidLatest,
            'product_uid' => $kaos->uid,
            'harga_beli' => 38000,
        ]);

        $coaCogs = ChartOfAccount::where('kode', '5-1100')->firstOrFail();
        $this->assertEquals(
            76000,
            (int) GeneralLedger::where('reference_type', 'sale')
                ->where('reference_uid', $saleUidLatest)
                ->where('chart_of_account_uid', $coaCogs->uid)
                ->sum('debit')
        );

        // Case B: mode 'average' (Konveksi)
        AppSetting::setValue(AppSetting::HPP_ADJUSTMENT_METHOD, 'average');

        $resAverage = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 110000,
                'items' => [
                    ['product_uid' => $kaos->uid, 'quantity' => 2],
                ],
            ]);

        $resAverage->assertCreated();
        $saleUidAverage = $resAverage->json('data.uid');

        $this->assertDatabaseHas('sale_items', [
            'sale_uid' => $saleUidAverage,
            'product_uid' => $kaos->uid,
            'harga_beli' => 35500,
        ]);

        $this->assertEquals(
            71000,
            (int) GeneralLedger::where('reference_type', 'sale')
                ->where('reference_uid', $saleUidAverage)
                ->where('chart_of_account_uid', $coaCogs->uid)
                ->sum('debit')
        );
    }

    public function test_regular_stock_transfer_uses_global_hpp_adjustment_method_average(): void
    {
        Config::set('multistore.enabled', true);

        $pusat = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Pusat', 'is_active' => true, 'is_central' => true]);
        $cabang = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Cabang A', 'is_active' => true]);

        $admin = User::create([
            'name' => 'Admin Multistore',
            'username' => 'admin_transfer_hpp',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $admin->assignRole('admin');
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        // Set global HPP setting with store_uid = null (as SettingController does in multistore mode)
        AppSetting::withoutGlobalScope('store')->updateOrCreate(
            ['key' => AppSetting::HPP_ADJUSTMENT_METHOD, 'store_uid' => null],
            ['value' => 'average']
        );

        $product = Product::create([
            'nama' => 'Kaos Premium 24s - M',
            'barcode' => 'KAOS-PRM-M',
            'stok' => 0,
            'harga_beli' => 42000,
            'harga_beli_avg' => 36000,
            'harga_jual' => 60000,
            'status' => 'active',
        ]);

        // Source stock 20 pcs: latest=42000, avg=36000
        ProductStore::withoutGlobalScope('store')->updateOrCreate(
            ['product_uid' => $product->uid, 'store_uid' => $pusat->uid],
            [
                'stok' => 20,
                'harga_beli' => 42000,
                'harga_beli_avg' => 36000,
                'harga_jual' => 60000,
                'margin' => 42.86,
                'status' => 'active',
            ]
        );

        // Dest already holds 10 pcs: latest=39000, avg=33000
        ProductStore::withoutGlobalScope('store')->updateOrCreate(
            ['product_uid' => $product->uid, 'store_uid' => $cabang->uid],
            [
                'stok' => 10,
                'harga_beli' => 39000,
                'harga_beli_avg' => 33000,
                'harga_jual' => 60000,
                'margin' => 53.85,
                'status' => 'active',
            ]
        );

        $transfer = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'tipe_transfer' => 'reguler',
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 10],
                ],
            ])
            ->assertStatus(201);

        $transferUid = $transfer->json('data.uid');
        $itemUid = $transfer->json('data.items.0.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/items/{$itemUid}/receive", ['status' => 'received'])
            ->assertOk();

        $destRec = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product->uid)
            ->where('store_uid', $cabang->uid)
            ->firstOrFail();

        // Expected average: (10 * 33000 + 10 * 36000) / 20 = 34500 (not 40500 from latest!)
        $this->assertEquals(20, (float) $destRec->stok);
        $this->assertEquals(34500, (int) $destRec->harga_beli_avg);
    }
}
