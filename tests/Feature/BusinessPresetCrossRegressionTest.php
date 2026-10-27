<?php

namespace Tests\Feature;

use App\Domain\Sales\Contracts\SaleExtension;
use App\Domain\Sales\Extensions\ConfectionerySaleExtension;
use App\Domain\Sales\Extensions\PharmacySaleExtension;
use App\Domain\Sales\Extensions\RetailSaleExtension;
use App\Models\AppLicense;
use App\Models\CashAccount;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LicenseClientService;
use App\Support\AppProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessPresetCrossRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $cashierUser;
    protected User $adminUser;
    protected CashAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config(['licensing.bypass' => false]);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        $this->store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Retail & Konveksi Test',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->cashAccount = CashAccount::create([
            'uid' => 1,
            'nama' => 'Kas Kasir',
            'tipe' => 'cash',
            'saldo' => 1000000,
        ]);

        CashAccount::create([
            'uid' => 2,
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 5000000,
        ]);

        $this->cashierUser = User::factory()->create([
            'username' => 'cashier_regression_user',
        ]);
        $this->cashierUser->assignRole('kasir');
        $this->cashierUser->stores()->syncWithoutDetaching([$this->store->uid]);

        $this->adminUser = User::factory()->create([
            'username' => 'admin_regression_user',
        ]);
        $this->adminUser->assignRole('admin');
        $this->adminUser->stores()->syncWithoutDetaching([$this->store->uid]);
    }

    protected function setPreset(string $type): void
    {
        AppLicense::query()->delete();
        AppLicense::create([
            'license_key' => 'LIC-TEST-' . strtoupper($type),
            'license_secret' => 'test-secret',
            'business_type' => $type,
            'status' => 'active',
            'expires_at' => now()->addYear(),
            'active_addons' => ['purchasing', 'debts', 'accounting'],
        ]);

        app(LicenseClientService::class)->clearLicenseCache();
        $this->app->forgetInstance(SaleExtension::class);
    }

    public function test_retail_preset_operates_cleanly_without_pharmacy_data(): void
    {
        $this->setPreset('retail');

        $this->assertTrue(AppProfile::isRetail());
        $this->assertFalse(AppProfile::isPharmacy());
        $this->assertFalse(AppProfile::isConfectionery());
        $this->assertInstanceOf(RetailSaleExtension::class, app(SaleExtension::class));

        // Create standard retail product
        $product = Product::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Biskuit Roma Kelapa',
            'harga_beli' => 8000,
            'harga' => 10000,
            'stok' => 50,
            'status' => 'active',
        ]);

        // Standard Retail Checkout via API
        $payload = [
            'store_uid' => $this->store->uid,
            'nama_transaksi' => 'Transaksi Retail Biasa',
            'metode_pembayaran' => 'cash',
            'cash_received' => 20000,
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'quantity' => 2,
                ],
            ],
        ];

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/transactions', $payload);

        $response->assertStatus(201);
        $data = $response->json('data');

        $this->assertEquals(20000, $data['subtotal']);
        $this->assertEquals(20000, $data['total']);

        // Assert store inventory properly deducted to 48
        $this->assertEquals(48, $product->fresh()->stok);

        // Assert NO batches exist for this product
        $this->assertDatabaseMissing('product_batches', [
            'product_uid' => $product->uid,
        ]);

        // Assert NO prescription histories exist
        $this->assertDatabaseMissing('prescription_histories', [
            'sale_uid' => $data['uid'],
        ]);

        // Assert GL balance
        $entries = GeneralLedger::where('transaksi_uid', $data['uid'])->get();
        if ($entries->isNotEmpty()) {
            $totalDebit = $entries->sum('debit');
            $totalCredit = $entries->sum('kredit');
            $this->assertEquals($totalDebit, $totalCredit, 'GL debit and credit must be balanced for retail checkout');
        }
    }

    public function test_retail_receiving_creates_no_batches_when_expiry_omitted(): void
    {
        $this->setPreset('retail');

        $supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'PT Sembako Retail',
            'telepon' => '0812345678',
            'alamat' => 'Jl. Merdeka No. 10',
        ]);

        $product = Product::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Kopi Kapal Api',
            'harga_beli' => 1500,
            'harga' => 2000,
            'stok' => 10,
            'status' => 'active',
        ]);

        $payload = [
            'store_uid' => $this->store->uid,
            'supplier_uid' => $supplier->uid,
            'tanggal_penerimaan' => now()->toDateString(),
            'status_pembayaran' => 'pending',
            'status' => 'completed',
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'kuantitas' => 20,
                    'harga_beli' => 1500,
                    'subtotal' => 30000,
                    // No expired_date, no batch_number
                ],
            ],
        ];

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/receiving/bulk', $payload);

        $response->assertStatus(201);

        // Inventory should be 10 + 20 = 30
        $this->assertEquals(30, $product->fresh()->stok);

        // Zero batch created
        $this->assertEquals(0, ProductBatch::where('product_uid', $product->uid)->count());
    }

    public function test_retail_and_confectionery_cannot_access_pharmacy_routes(): void
    {
        // 1. In Retail Mode
        $this->setPreset('retail');

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/prescriptions');

        $response->assertStatus(403);
        $this->assertStringContainsString('Modul ini hanya tersedia untuk jenis usaha: pharmacy', $response->json('message'));

        // 2. In Confectionery Mode
        $this->setPreset('confectionery');

        $this->assertTrue(AppProfile::isConfectionery());
        $this->assertInstanceOf(ConfectionerySaleExtension::class, app(SaleExtension::class));

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/prescriptions');

        $response->assertStatus(403);
        $this->assertStringContainsString('Modul ini hanya tersedia untuk jenis usaha: pharmacy', $response->json('message'));
    }

    public function test_confectionery_checkout_runs_smoothly(): void
    {
        $this->setPreset('confectionery');

        $product = Product::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Baju Seragam Drill',
            'harga_beli' => 45000,
            'harga' => 75000,
            'stok' => 25,
            'status' => 'active',
        ]);

        $payload = [
            'store_uid' => $this->store->uid,
            'nama_transaksi' => 'Order Konveksi Seragam',
            'metode_pembayaran' => 'cash',
            'cash_received' => 75000,
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'quantity' => 1,
                ],
            ],
        ];

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/transactions', $payload);

        $response->assertStatus(201);
        $data = $response->json('data');

        $this->assertEquals(75000, $data['total']);
        $this->assertEquals(24, $product->fresh()->stok);
    }
}
