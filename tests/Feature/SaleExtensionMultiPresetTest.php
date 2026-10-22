<?php

namespace Tests\Feature;

use App\Domain\Sales\Contracts\SaleExtension;
use App\Domain\Sales\Extensions\ConfectionerySaleExtension;
use App\Domain\Sales\Extensions\PharmacySaleExtension;
use App\Domain\Sales\Extensions\RetailSaleExtension;
use App\Models\AppLicense;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\LicenseClientService;
use App\Support\AppProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleExtensionMultiPresetTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['licensing.bypass' => false]);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);

        $this->store = Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Uji Preset',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->user = User::factory()->create([
            'username' => 'cashier_preset_test',
        ]);
        $this->user->stores()->syncWithoutDetaching([$this->store->uid]);
    }

    public function test_binds_retail_sale_extension_by_default(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-RETAIL-01',
            'license_secret' => 'secret',
            'business_type' => 'retail',
            'status' => 'active',
        ]);
        app(LicenseClientService::class)->clearLicenseCache();

        $this->assertEquals('retail', AppProfile::type());
        $extension = app(SaleExtension::class);

        $this->assertInstanceOf(RetailSaleExtension::class, $extension);
        $this->assertNotInstanceOf(ConfectionerySaleExtension::class, $extension);
        $this->assertNotInstanceOf(PharmacySaleExtension::class, $extension);
    }

    public function test_binds_confectionery_sale_extension(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-CONF-01',
            'license_secret' => 'secret',
            'business_type' => 'confectionery',
            'status' => 'active',
        ]);
        app(LicenseClientService::class)->clearLicenseCache();

        $this->assertEquals('confectionery', AppProfile::type());
        $extension = app(SaleExtension::class);

        $this->assertInstanceOf(ConfectionerySaleExtension::class, $extension);
        $this->assertInstanceOf(RetailSaleExtension::class, $extension); // Inheritance
    }

    public function test_binds_pharmacy_sale_extension(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-PHARM-01',
            'license_secret' => 'secret',
            'business_type' => 'pharmacy',
            'status' => 'active',
        ]);
        app(LicenseClientService::class)->clearLicenseCache();

        $this->assertEquals('pharmacy', AppProfile::type());
        $extension = app(SaleExtension::class);

        $this->assertInstanceOf(PharmacySaleExtension::class, $extension);
    }

    public function test_checkout_works_across_all_presets(): void
    {
        \Spatie\Permission\Models\Permission::findOrCreate('create_sales', 'web');
        $this->user->givePermissionTo('create_sales');

        $product = Product::create([
            'nama' => 'Kaos Uji Preset',
            'merek' => 'Polos',
            'stok' => 50,
            'harga' => 15000,
            'harga_jual' => 15000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $ps = $product->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 15000,
            'stok' => 50,
        ]);

        foreach (['retail', 'confectionery', 'pharmacy'] as $preset) {
            AppLicense::query()->delete();
            AppLicense::create([
                'license_key' => "LIC-TEST-{$preset}",
                'license_secret' => 'secret',
                'business_type' => $preset,
                'status' => 'active',
            ]);
            app(LicenseClientService::class)->clearLicenseCache();

            $response = $this->actingAs($this->user, 'sanctum')
                ->withHeader('X-Store-UID', $this->store->uid)
                ->postJson('/api/v1/transactions', [
                    'metode_pembayaran' => 'cash',
                    'nominal_bayar' => 20000,
                    'items' => [
                        [
                            'product_uid' => $product->uid,
                            'quantity' => 1,
                        ],
                    ],
                ]);

            $response->assertStatus(201)
                ->assertJsonPath('data.metode_pembayaran', 'cash')
                ->assertJsonPath('data.total', 15000);
        }

        // 3 items bought across 3 presets -> stock should be 50 - 3 = 47
        $this->assertEquals(47, (float) $product->fresh()->stok);
    }
}
