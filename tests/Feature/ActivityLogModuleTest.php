<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\Sale;
use App\Models\SupplierPayment;
use Spatie\Permission\Models\Role;

class ActivityLogModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolve_modules_maps_correctly(): void
    {
        $this->assertEquals(['penjualan'], ActivityLog::resolveModules('create_sale', Sale::class));
        $this->assertEquals(['pembelian', 'hutang'], ActivityLog::resolveModules('x', SupplierPayment::class));
        $this->assertEquals(['pengguna'], ActivityLog::resolveModules('login', null));
        $this->assertEquals(['pengguna'], ActivityLog::resolveModules('assign_permission', Role::class));
    }

    public function test_log_stores_module_and_accessor_returns_array(): void
    {
        $user = User::factory()->create(['username' => 'testuser1']);
        $this->actingAs($user);
        
        $sale = new Sale();
        $sale->uid = 'test-sale-uid';
        $log = ActivityLog::log('create_sale', 'desc', $sale);
        
        $this->assertEquals(',penjualan,', $log->getRawOriginal('module'));
        $this->assertEquals(['penjualan'], $log->module);
    }

    public function test_index_filters_by_module(): void
    {
        $user = User::factory()->create(['username' => 'testuser2']);
        $role = Role::create(['name' => 'admin']);
        $role->givePermissionTo(\Spatie\Permission\Models\Permission::create(['name' => 'view_audit_logs']));
        $user->assignRole($role);
        $this->actingAs($user);

        ActivityLog::create([
            'user_uid' => $user->uid,
            'action' => 'a1',
            'module' => ',pembelian,',
            'description' => 'desc1',
        ]);
        ActivityLog::create([
            'user_uid' => $user->uid,
            'action' => 'a2',
            'module' => ',kas,',
            'description' => 'desc2',
        ]);

        $response = $this->getJson('/api/v1/activity-logs?module=pembelian');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('a1', $response->json('data.0.action'));

        $response = $this->getJson('/api/v1/activity-logs?module=kas');
        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('a2', $response->json('data.0.action'));
    }

    public function test_backfill_command_fills_null_modules(): void
    {
        $user = User::factory()->create(['username' => 'testuser3']);
        $log = ActivityLog::create([
            'user_uid' => $user->uid,
            'action' => 'create_sale',
            'model_type' => Sale::class,
            'module' => null,
            'description' => 'desc',
        ]);

        $this->artisan('activity-log:backfill-module');
        
        $log->refresh();
        $this->assertEquals(',penjualan,', $log->getRawOriginal('module'));
    }
}
