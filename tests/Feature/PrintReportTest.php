<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrintReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $cashierUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_print',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_print',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_cashier_cannot_access_print_reports(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi')
            ->assertStatus(403);
    }

    public function test_authorized_user_can_access_print_reports(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi');
            
        // Initially will be 404 because view won't exist, but won't be 403
        $this->assertNotEquals(403, $response->status());
    }

    public function test_report_layout_resolution(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi?paper_size=F4&orientation=landscape');
        
        $response->assertOk();
        $response->assertSee('8.5in 13in landscape'); // F4 size mapping
    }
}
