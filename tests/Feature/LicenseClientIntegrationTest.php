<?php

namespace Tests\Feature;

use App\Models\AppLicense;
use App\Models\User;
use App\Services\HmacService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicenseClientIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        // Enable licensing checking explicitly for this test
        config(['licensing.bypass' => false]);
        config(['licensing.portal_url' => 'https://mock-portal.mitrasovapos.my.id']);

        $this->adminUser = User::factory()->create([
            'username' => 'testadmin_' . uniqid(),
        ]);
    }

    public function test_get_license_status_when_not_activated(): void
    {
        $response = $this->getJson('/api/v1/license/status');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'has_license' => false,
                    'status' => 'not_activated',
                    'business_type' => 'retail',
                    'can_operate' => false,
                ],
            ]);
    }

    public function test_activate_license_successfully(): void
    {
        $secret = 'mock_secret_key_1234567890abcdef1234567890';
        $payloadData = [
            'valid' => true,
            'app_code' => 'pos',
            'license_key' => 'LIC-POS-MOCKTEST123',
            'license_secret' => $secret,
            'instance_name' => 'Toko Barokah',
            'domain_instance' => 'localhost',
            'client_name' => 'Budi Santoso',
            'subscription_type' => 'pro',
            'business_type' => 'confectionery',
            'server_type' => 'cloud',
            'status' => 'active',
            'expires_at' => now()->addMonths(6)->toIso8601String(),
            'is_grace_period' => false,
            'grace_period_days' => 7,
            'active_addons' => ['production', 'assets', 'accounting'],
            'timestamp' => now()->timestamp,
        ];
        $payloadData['signature'] = HmacService::sign($payloadData, $secret);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/activate' => Http::response([
                'status' => 'success',
                'message' => 'Aktivasi lisensi berhasil',
                'data' => $payloadData,
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/activate', [
                'license_key' => 'LIC-POS-MOCKTEST123',
                'instance_name' => 'Toko Barokah',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Aktivasi lisensi berhasil.',
                'data' => [
                    'has_license' => true,
                    'status' => 'active',
                    'can_operate' => true,
                    'subscription_type' => 'pro',
                    'business_type' => 'confectionery',
                    'active_addons' => ['production', 'assets', 'accounting'],
                ],
            ]);

        $this->assertDatabaseHas('app_licenses', [
            'license_key' => 'LIC-POS-MOCKTEST123',
            'status' => 'active',
            'subscription_type' => 'pro',
            'business_type' => 'confectionery',
        ]);
    }

    public function test_switching_or_replacing_license_key_cleans_up_old_license(): void
    {
        // 1. Existing old license
        AppLicense::create([
            'license_key' => 'LIC-POS-OLD123',
            'license_secret' => 'old_secret',
            'instance_name' => 'Toko Lama',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        $this->assertDatabaseCount('app_licenses', 1);

        // 2. Mock portal activation for new key
        $newSecret = 'new_secret_key_4567890abcdef';
        $payloadData = [
            'valid' => true,
            'app_code' => 'pos',
            'license_key' => 'LIC-POS-NEW456',
            'license_secret' => $newSecret,
            'instance_name' => 'Toko Baru Berkah',
            'domain_instance' => 'localhost',
            'client_name' => 'Budi Santoso',
            'subscription_type' => 'enterprise',
            'server_type' => 'cloud',
            'status' => 'active',
            'expires_at' => now()->addYear()->toIso8601String(),
            'is_grace_period' => false,
            'grace_period_days' => 7,
            'active_addons' => ['production', 'accounting', 'assets', 'consignment'],
            'timestamp' => now()->timestamp,
        ];
        $payloadData['signature'] = HmacService::sign($payloadData, $newSecret);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/activate' => Http::response([
                'status' => 'success',
                'message' => 'Aktivasi lisensi berhasil',
                'data' => $payloadData,
            ], 200),
        ]);

        // 3. Activate new license key
        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/activate', [
                'license_key' => 'LIC-POS-NEW456',
                'instance_name' => 'Toko Baru Berkah',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'license_key' => 'LIC-POS-NEW456',
                    'subscription_type' => 'enterprise',
                    'instance_name' => 'Toko Baru Berkah',
                ],
            ]);

        // 4. Assert old key is gone and only 1 active record remains in app_licenses
        $this->assertDatabaseCount('app_licenses', 1);
        $this->assertDatabaseMissing('app_licenses', ['license_key' => 'LIC-POS-OLD123']);
        $this->assertDatabaseHas('app_licenses', [
            'license_key' => 'LIC-POS-NEW456',
            'instance_name' => 'Toko Baru Berkah',
            'subscription_type' => 'enterprise',
        ]);
    }

    public function test_activate_license_fails_with_invalid_key(): void
    {
        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/activate' => Http::response([
                'message' => 'Lisensi tidak ditemukan atau tidak valid.',
            ], 404),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/activate', [
                'license_key' => 'LIC-POS-INVALID',
            ]);

        $response->assertStatus(404)
            ->assertJson([
                'message' => 'Lisensi tidak ditemukan atau tidak valid.',
            ]);
    }

    public function test_sync_license_from_portal(): void
    {
        $secret = 'mock_secret_key_sync';
        $license = AppLicense::create([
            'license_key' => 'LIC-POS-SYNC123',
            'license_secret' => $secret,
            'status' => 'active',
            'subscription_type' => 'starter',
            'expires_at' => now()->addDays(2),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        $verifyPayload = [
            'valid' => true,
            'app_code' => 'pos',
            'license_key' => 'LIC-POS-SYNC123',
            'status' => 'active',
            'subscription_type' => 'enterprise',
            'business_type' => 'confectionery',
            'expires_at' => now()->addYear()->toIso8601String(),
            'is_grace_period' => false,
            'grace_period_days' => 7,
            'active_addons' => ['production', 'assets', 'accounting', 'consignment'],
            'timestamp' => now()->timestamp,
        ];
        $verifyPayload['signature'] = HmacService::sign($verifyPayload, $secret);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/verify' => Http::response([
                'status' => 'success',
                'message' => 'Verifikasi lisensi berhasil',
                'data' => $verifyPayload,
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/sync');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'subscription_type' => 'enterprise',
                    'business_type' => 'confectionery',
                    'active_addons' => ['production', 'assets', 'accounting', 'consignment'],
                ],
            ]);

        $this->assertEquals('enterprise', $license->fresh()->subscription_type);
        $this->assertEquals('confectionery', $license->fresh()->business_type);
        $this->assertCount(4, $license->fresh()->active_addons);
    }

    public function test_sync_returns_data_when_expired_past_grace_period(): void
    {
        $secret = 'secret_key_123456';
        $license = AppLicense::create([
            'license_key' => 'LIC-POS-EXPIRED123',
            'license_secret' => $secret,
            'status' => 'active',
            'expires_at' => now()->subDays(10),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        $expiredPayload = [
            'valid' => false,
            'app_code' => 'pos',
            'license_key' => 'LIC-POS-EXPIRED123',
            'instance_name' => 'Toko Barokah',
            'client_name' => 'Budi',
            'subscription_type' => 'annual',
            'server_type' => 'cloud',
            'status' => 'expired',
            'expires_at' => now()->subDays(10)->toIso8601String(),
            'is_grace_period' => false,
            'grace_period_days' => 7,
            'active_addons' => [],
            'timestamp' => now()->timestamp,
        ];
        $expiredPayload['signature'] = HmacService::sign($expiredPayload, $secret);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/verify' => Http::response([
                'status' => 'error',
                'message' => 'Masa aktif lisensi telah berakhir.',
                'data' => $expiredPayload,
            ], 402),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/sync');

        $response->assertStatus(402)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Masa aktif lisensi telah berakhir.')
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.can_operate', false);

        $this->assertEquals('expired', $license->fresh()->status);
    }

    public function test_operations_blocked_when_not_activated(): void
    {
        // Settings index requires auth but not whitelisted from license
        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/settings');

        $response->assertStatus(402)
            ->assertJson([
                'license_status' => 'not_activated',
                'can_operate' => false,
            ]);
    }

    public function test_operations_allowed_during_grace_period(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-GRACE123',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->subDays(2), // expired 2 days ago
            'grace_period_days' => 7,          // 5 days remaining in grace
            'active_addons' => [],
        ]);

        $statusResponse = $this->getJson('/api/v1/license/status');
        $statusResponse->assertStatus(200)
            ->assertJson([
                'data' => [
                    'status' => 'grace_period',
                    'is_grace_period' => true,
                    'can_operate' => true,
                ],
            ]);

        // Operations should NOT be blocked by CheckLicenseStatus
        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/settings');

        // Not 402, meaning license allowed the request to reach controller
        $this->assertNotEquals(402, $response->status());
    }

    public function test_operations_blocked_when_expired_past_grace_period(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-EXPIRED123',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->subDays(10), // expired 10 days ago (> 7 days)
            'grace_period_days' => 7,
            'active_addons' => [],
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/settings');

        $response->assertStatus(402)
            ->assertJson([
                'license_status' => 'expired',
                'can_operate' => false,
            ]);
    }

    public function test_operations_blocked_when_suspended(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-SUSPEND123',
            'license_secret' => 'secret',
            'status' => 'suspended',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => [],
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/settings');

        $response->assertStatus(403)
            ->assertJson([
                'license_status' => 'suspended',
                'can_operate' => false,
            ]);
    }

    public function test_addon_middleware_blocks_unlicensed_module(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-NO-ADDON',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'], // Only production active, NO 'consignment'
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/consignment/receiving');

        $response->assertStatus(403)
            ->assertJson([
                'required_addon' => 'consignment',
                'status' => 'addon_not_purchased',
            ]);
    }

    public function test_multi_store_addon_blocks_unlicensed_stock_transfers_and_store_creation(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-SINGLE-STORE',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'], // NO 'multi_store'
        ]);

        // Seed 1st store so next creation requires multi_store
        \Spatie\Permission\Models\Permission::findOrCreate('manage_stores');
        \Spatie\Permission\Models\Permission::findOrCreate('view_stock_transfers');
        $this->adminUser->givePermissionTo(['manage_stores', 'view_stock_transfers']);

        $store1 = \App\Models\Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Pusat',
            'is_active' => true,
            'is_central' => true,
        ]);
        $this->adminUser->stores()->syncWithoutDetaching([$store1->uid]);

        // 1. Stock transfers route should be blocked
        $responseTransfer = $this->actingAs($this->adminUser)
            ->withHeader('X-Store-UID', $store1->uid)
            ->getJson('/api/v1/inventory/stock-transfers');

        $responseTransfer->assertStatus(403)
            ->assertJson([
                'required_addon' => 'multi_store',
                'status' => 'addon_not_purchased',
            ]);

        // 2. Creating a 2nd store should be blocked
        $responseCreateStore = $this->actingAs($this->adminUser)
            ->withHeader('X-Store-UID', $store1->uid)
            ->postJson('/api/v1/stores', [
                'nama' => 'Cabang Kedua',
            ]);

        $responseCreateStore->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'message' => "Fitur Multi-Store membutuhkan add-on 'multi_store' yang aktif.",
            ]);
    }

    public function test_get_catalog_proxy(): void
    {
        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/pricing-catalog' => Http::response([
                'status' => 'success',
                'message' => 'Katalog harga berhasil dimuat',
                'data' => [
                    ['code' => 'pos', 'nama' => 'POS Retail'],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/v1/license/catalog');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'message' => 'Katalog harga berhasil dimuat',
            ]);
    }

    public function test_create_order_proxy(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/orders' => Http::response([
                'status' => 'success',
                'message' => 'Pesanan berhasil dibuat',
                'data' => [
                    'invoice_number' => 'INV/2026/09/0001',
                    'total_amount' => 500000,
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/orders', [
                'billing_period' => 'annual',
                'include_base_product' => true,
                'addon_ids' => ['production', 'accounting'],
                'custom_days' => 45,
                'prorate' => true,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'invoice_number' => 'INV/2026/09/0001',
                    'total_amount' => 500000,
                ],
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->url() === 'https://mock-portal.mitrasovapos.my.id/api/v1/license/orders' &&
                $request['custom_days'] === 45 &&
                $request['prorate'] === true;
        });
    }

    public function test_get_invoices_proxy(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/invoices*' => Http::response([
                'status' => 'success',
                'message' => 'Daftar invoice berhasil dimuat',
                'data' => [
                    ['invoice_number' => 'INV/2026/09/0001', 'total_amount' => 500000],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/license/invoices');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    ['invoice_number' => 'INV/2026/09/0001'],
                ],
            ]);
    }

    public function test_get_invoice_pdf_proxy(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/invoices/*' => Http::response(
                '%PDF-1.4 mock pdf binary',
                200,
                ['Content-Type' => 'application/pdf']
            ),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->get('/api/v1/license/invoices/INV-2026-09-0001/pdf');

        $response->assertStatus(200);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline; filename="Invoice-INV-2026-09-0001.pdf"', $response->headers->get('Content-Disposition'));
    }

    public function test_check_coupon_proxy(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/coupons/check' => Http::response([
                'status' => 'success',
                'message' => 'Kupon valid dan berhasil diterapkan',
                'data' => [
                    'valid' => true,
                    'coupon' => [
                        'code' => 'HEMAT50',
                        'discount_amount' => 50000,
                        'subtotal' => 200000,
                        'final_amount' => 150000,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/coupons/check', [
                'coupon_code' => 'HEMAT50',
                'billing_period' => 'monthly',
                'include_base_product' => true,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'valid' => true,
                    'coupon' => [
                        'code' => 'HEMAT50',
                        'discount_amount' => 50000,
                    ],
                ],
            ]);
    }

    public function test_calculate_prorate_proxy(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/prorate/calculate' => Http::response([
                'status' => 'success',
                'message' => 'Kalkulasi prorate berhasil didapatkan.',
                'data' => [
                    'remaining_days' => 20,
                    'total_days' => 30,
                    'prorated_amount' => 100000,
                    'slider_ticks' => [7, 14, 30],
                    'items' => [
                        [
                            'addon_id' => 'addon_multi_store',
                            'addon_name' => 'Multi Store',
                            'prorated_price' => 100000,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/prorate/calculate', [
                'addon_ids' => ['addon_multi_store'],
                'custom_days' => 14,
                'with_renewal' => true,
                'renewal_period' => 'annual',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'remaining_days' => 20,
                    'total_days' => 30,
                    'prorated_amount' => 100000,
                    'slider_ticks' => [7, 14, 30],
                    'items' => [
                        [
                            'addon_id' => 'addon_multi_store',
                        ],
                    ],
                ],
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->url() === 'https://mock-portal.mitrasovapos.my.id/api/v1/license/prorate/calculate' &&
                $request['custom_days'] === 14 &&
                $request['with_renewal'] === true &&
                $request['renewal_period'] === 'annual';
        });
    }

    public function test_calculate_prorate_proxy_with_per_addon_format(): void
    {
        AppLicense::create([
            'license_key' => 'LIC-POS-ACTIVE-01',
            'license_secret' => 'secret',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        Http::fake([
            'https://mock-portal.mitrasovapos.my.id/api/v1/license/prorate/calculate' => Http::response([
                'status' => 'success',
                'message' => 'Kalkulasi prorate berhasil didapatkan.',
                'data' => [
                    'remaining_days' => 20,
                    'total_days' => 30,
                    'prorated_amount' => 150000,
                    'slider_ticks' => [7, 14, 30],
                    'items' => [
                        [
                            'addon_id' => 'addon_multi_store',
                            'addon_name' => 'Multi Store',
                            'prorated_price' => 150000,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/license/prorate/calculate', [
                'addons' => [
                    ['id' => 'addon_multi_store', 'custom_days' => 15],
                ],
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'prorated_amount' => 150000,
                ],
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request) {
            return $request->url() === 'https://mock-portal.mitrasovapos.my.id/api/v1/license/prorate/calculate' &&
                isset($request['addons']) &&
                $request['addons'][0]['id'] === 'addon_multi_store' &&
                $request['addons'][0]['custom_days'] === 15;
        });
    }

    public function test_app_profile_helper_and_business_type_middleware(): void
    {
        // 1. Create a retail license
        $license = AppLicense::create([
            'license_key' => 'LIC-POS-RETAIL-01',
            'license_secret' => 'secret',
            'business_type' => 'retail',
            'status' => 'active',
            'expires_at' => now()->addMonth(),
            'grace_period_days' => 7,
            'active_addons' => ['production'], // Add-on aktif; modul produksi kini diizinkan untuk retail
        ]);

        $this->assertEquals('retail', \App\Support\AppProfile::type());
        $this->assertTrue(\App\Support\AppProfile::isRetail());
        $this->assertFalse(\App\Support\AppProfile::isConfectionery());

        $store = \App\Models\Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);
        $this->adminUser->stores()->syncWithoutDetaching([$store->uid]);

        \Spatie\Permission\Models\Permission::findOrCreate('view_production', 'web');
        $this->adminUser->givePermissionTo('view_production');

        // 2. Retail + add-on production lolos gate business type (dipakai paket FnB)
        $response = $this->actingAs($this->adminUser)
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/productions');

        $response->assertStatus(200);

        // 3. Business type di luar retail/confectionery tetap diblokir
        $license->update(['business_type' => 'pharmacy']);
        app(\App\Services\LicenseClientService::class)->clearLicenseCache();

        $blocked = $this->actingAs($this->adminUser)
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/productions');

        $blocked->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'required_business_types' => ['confectionery', 'retail'],
                'current_business_type' => 'pharmacy',
            ]);

        // 4. Confectionery tetap lolos
        $license->update(['business_type' => 'confectionery']);
        app(\App\Services\LicenseClientService::class)->clearLicenseCache();

        $this->assertEquals('confectionery', \App\Support\AppProfile::type());
        $this->assertTrue(\App\Support\AppProfile::isConfectionery());

        $responseAllowed = $this->actingAs($this->adminUser)
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/productions');

        $responseAllowed->assertStatus(200);
    }
}
