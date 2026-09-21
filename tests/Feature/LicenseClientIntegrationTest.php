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
                    'active_addons' => ['production', 'assets', 'accounting'],
                ],
            ]);

        $this->assertDatabaseHas('app_licenses', [
            'license_key' => 'LIC-POS-MOCKTEST123',
            'status' => 'active',
            'subscription_type' => 'pro',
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
                    'active_addons' => ['production', 'assets', 'accounting', 'consignment'],
                ],
            ]);

        $this->assertEquals('enterprise', $license->fresh()->subscription_type);
        $this->assertCount(4, $license->fresh()->active_addons);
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
}
