<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function makeUser(string $role): User
    {
        $user = User::create([
            'name' => ucfirst($role),
            'username' => $role . '_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_admin_can_list_stores(): void
    {
        $admin = $this->makeUser('admin');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/stores')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['*' => ['uid', 'nama', 'is_active']]]);
    }

    public function test_admin_can_create_store_and_it_is_provisioned(): void
    {
        $admin = $this->makeUser('admin');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/stores', [
                'nama' => 'Toko Baru',
                'alamat' => 'Jl. Test',
                'telepon' => '12345',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('nama', 'Toko Baru');

        $uid = $response->json('uid');
        $this->assertNotNull($uid);

        // Store is provisioned with COA tree, cash accounts and default settings.
        $this->assertDatabaseHas('chart_of_accounts', ['store_uid' => $uid]);
        $this->assertDatabaseHas('cash_accounts', ['store_uid' => $uid]);
        $this->assertDatabaseHas('app_settings', ['key' => 'cash_account_register_uid']);

        // Creator is linked to the new store and gets it as default.
        $store = Store::find($uid);
        $this->assertTrue($store->users()->where('user_uid', $admin->uid)->exists());
        $this->assertSame($uid, $admin->fresh()->store_uid);
    }

    public function test_admin_can_show_store(): void
    {
        $admin = $this->makeUser('admin');
        $store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Show Store',
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/stores/' . $store->uid)
            ->assertStatus(200)
            ->assertJsonPath('uid', $store->uid);
    }

    public function test_admin_can_view_store_users(): void
    {
        $admin = $this->makeUser('admin');
        $store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Users Store',
            'is_active' => true,
        ]);
        $store->users()->syncWithoutDetaching([$admin->uid]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/stores/' . $store->uid . '/users')
            ->assertStatus(200);
    }

    public function test_cashier_cannot_create_store(): void
    {
        $cashier = $this->makeUser('kasir');

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/stores', ['nama' => 'Blocked'])
            ->assertStatus(403);
    }

    public function test_manager_can_view_but_not_create_stores(): void
    {
        $manager = $this->makeUser('manajer_toko');

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/stores')
            ->assertStatus(200);

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/stores', ['nama' => 'Blocked'])
            ->assertStatus(403);
    }

    public function test_admin_can_assign_users_to_store(): void
    {
        $admin = $this->makeUser('admin');
        $store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Assign Store',
            'is_active' => true,
        ]);
        $admin->stores()->syncWithoutDetaching([$store->uid]);
        $user = User::create([
            'name' => 'Member',
            'username' => 'member_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/stores/' . $store->uid . '/users', [
                'user_uids' => [$user->uid],
            ])
            ->assertStatus(200);

        $this->assertTrue($store->users()->where('user_uid', $user->uid)->exists());
        $this->assertTrue($user->stores()->where('store_uid', $store->uid)->exists());
    }

    public function test_admin_can_detach_user_from_store(): void
    {
        $admin = $this->makeUser('admin');
        $store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Detach Store',
            'is_active' => true,
        ]);
        $admin->stores()->syncWithoutDetaching([$store->uid]);
        $user = User::create([
            'name' => 'Member',
            'username' => 'member_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $store->users()->syncWithoutDetaching([$user->uid]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/stores/' . $store->uid . '/users/' . $user->uid)
            ->assertStatus(200);

        $this->assertFalse($store->users()->where('user_uid', $user->uid)->exists());
    }

    public function test_inactive_store_is_rejected_via_header_in_enabled_mode(): void
    {
        Config::set('multistore.enabled', true);

        $admin = $this->makeUser('admin');
        $store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Inactive Store',
            'is_active' => true,
        ]);
        $admin->stores()->syncWithoutDetaching([$store->uid]);
        $admin->store_uid = $store->uid;
        $admin->save();

        $store->update(['is_active' => false]);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/stores')
            ->assertStatus(404);
    }
}
