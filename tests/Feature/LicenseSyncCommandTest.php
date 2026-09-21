<?php

namespace Tests\Feature;

use App\Models\AppLicense;
use App\Services\HmacService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicenseSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_fails_when_no_license(): void
    {
        $this->artisan('license:sync')
            ->expectsOutput('Memulai sinkronisasi lisensi dengan server portal...')
            ->assertExitCode(1);
    }

    public function test_command_syncs_successfully(): void
    {
        $secret = 'test_secret_sync_cmd';
        $license = AppLicense::create([
            'license_key' => 'LIC-POS-CMDTEST',
            'license_secret' => $secret,
            'status' => 'active',
            'subscription_type' => 'starter',
            'expires_at' => now()->addDays(5),
            'grace_period_days' => 7,
            'active_addons' => ['production'],
        ]);

        $portalData = [
            'valid' => true,
            'app_code' => 'pos',
            'license_key' => 'LIC-POS-CMDTEST',
            'status' => 'active',
            'subscription_type' => 'pro',
            'expires_at' => now()->addMonths(3)->toIso8601String(),
            'is_grace_period' => false,
            'grace_period_days' => 7,
            'active_addons' => ['production', 'accounting'],
            'timestamp' => now()->timestamp,
        ];
        $portalData['signature'] = HmacService::sign($portalData, $secret);

        Http::fake([
            config('licensing.portal_url') . '/api/v1/license/verify' => Http::response([
                'status' => 'success',
                'message' => 'Verifikasi lisensi berhasil',
                'data' => $portalData,
            ], 200),
        ]);

        $this->artisan('license:sync')
            ->expectsOutput('Memulai sinkronisasi lisensi dengan server portal...')
            ->expectsOutput('Sinkronisasi berhasil!')
            ->assertExitCode(0);

        $this->assertEquals('pro', $license->fresh()->subscription_type);
        $this->assertEquals(['production', 'accounting'], $license->fresh()->active_addons);
    }
}
