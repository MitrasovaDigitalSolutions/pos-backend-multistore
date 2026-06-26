<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $managerUser;
    protected User $cashierUser;

    protected function setUp(): void
    {
        parent::setUp();

        // Seed roles and permissions
        $this->seed(RolePermissionSeeder::class);

        // Create Admin User
        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'email' => 'admin@pos.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        // Create Manager User
        $this->managerUser = User::create([
            'name' => 'Manager POS',
            'username' => 'manager_pos',
            'email' => 'manager@pos.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->managerUser->assignRole('manajer_toko');

        // Create Cashier User
        $this->cashierUser = User::create([
            'name' => 'Cashier Budi',
            'username' => 'cashier_budi',
            'email' => 'budi@pos.com',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_admin_can_list_users(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/users');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'uid',
                        'name',
                        'username',
                        'email',
                        'store_uid',
                        'status',
                        'roles',
                        'permissions',
                    ]
                ],
                'meta' => [
                    'current_page',
                    'last_page',
                    'per_page',
                    'total',
                ]
            ])
            ->assertJsonCount(3, 'data'); // Total 3 users seeded in setUp (admin, manager, cashier)
    }

    public function test_admin_can_create_user_with_roles(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Siti Kasir',
                'username' => 'kasir_siti',
                'email' => 'siti@pos.com',
                'password' => 'password123',
                'roles' => ['kasir'],
                'status' => 'active',
                'store_uid' => null
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.username', 'kasir_siti')
            ->assertJsonPath('data.roles.0', 'kasir');

        $this->assertDatabaseHas('users', [
            'username' => 'kasir_siti',
            'email' => 'siti@pos.com',
            'status' => 'active',
        ]);

        $newUser = User::where('username', 'kasir_siti')->first();
        $this->assertTrue($newUser->hasRole('kasir'));
    }

    public function test_admin_can_update_user_profile_and_roles(): void
    {
        $targetUser = User::create([
            'name' => 'John Supervisor',
            'username' => 'spv_john',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $targetUser->assignRole('supervisor');

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/users/{$targetUser->uid}", [
                'name' => 'John Store Manager',
                'username' => 'mgr_john', // Changed username
                'email' => 'john@pos.com',
                'roles' => ['manajer_toko'], // Changed role
                'status' => 'active',
                'store_uid' => null
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.username', 'mgr_john')
            ->assertJsonPath('data.roles.0', 'manajer_toko');

        $this->assertDatabaseHas('users', [
            'uid' => $targetUser->uid,
            'username' => 'mgr_john',
            'name' => 'John Store Manager',
        ]);

        $this->assertDatabaseMissing('users', [
            'username' => 'spv_john'
        ]);

        $updatedUser = $targetUser->fresh();
        $this->assertTrue($updatedUser->hasRole('manajer_toko'));
        $this->assertFalse($updatedUser->hasRole('supervisor'));
    }

    public function test_admin_can_deactivate_user(): void
    {
        $targetUser = User::create([
            'name' => 'John Cashier',
            'username' => 'cashier_john',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $targetUser->assignRole('kasir');

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$targetUser->uid}");

        $response->assertStatus(200)
            ->assertJsonPath('message', 'User berhasil dinonaktifkan.');

        $this->assertDatabaseHas('users', [
            'uid' => $targetUser->uid,
            'status' => 'inactive',
        ]);
    }

    public function test_manager_can_manage_users(): void
    {
        // 1. Manager can list users
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/users')
            ->assertStatus(200);

        // 2. Manager can view a user detail
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/users/{$this->cashierUser->uid}")
            ->assertStatus(200);

        // 3. Manager can create a user
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'New User From Manager',
                'username' => 'mgr_created',
                'email' => 'mgr_created@pos.com',
                'password' => 'password123',
                'roles' => ['kasir'],
                'status' => 'active',
            ]);
        $response->assertStatus(201);
        $newUserId = $response->json('data.uid');

        // 4. Manager can update a user
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/users/{$newUserId}", [
                'name' => 'Updated User From Manager',
                'username' => 'mgr_created_updated',
                'roles' => ['supervisor'],
                'status' => 'active',
            ])
            ->assertStatus(200);

        // 5. Manager can deactivate a user
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$newUserId}")
            ->assertStatus(200);
    }

    public function test_cashier_cannot_access_user_crud_operations(): void
    {
        // 1. Cannot list
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/users')
            ->assertStatus(403);

        // 2. Cannot create
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Hacker User',
                'username' => 'hacker',
                'password' => 'hacked123',
                'roles' => ['admin']
            ])
            ->assertStatus(403);

        // 3. Cannot delete/deactivate
        $this->actingAs($this->cashierUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$this->adminUser->uid}")
            ->assertStatus(403);
    }

    public function test_manager_cannot_create_user_with_admin_role(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Escalation Attempt',
                'username' => 'escalate',
                'password' => 'password123',
                'roles' => ['admin'],
                'status' => 'active',
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['username' => 'escalate']);
    }

    public function test_manager_cannot_promote_user_to_admin(): void
    {
        $target = User::create([
            'name' => 'Target Cashier',
            'username' => 'target_cashier',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $target->assignRole('kasir');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/users/{$target->uid}", [
                'name' => 'Target Cashier',
                'username' => 'target_cashier',
                'roles' => ['admin'],
                'status' => 'active',
            ])
            ->assertStatus(403);

        $this->assertFalse($target->fresh()->hasRole('admin'));
    }

    public function test_manager_cannot_modify_admin_user(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/users/{$this->adminUser->uid}", [
                'name' => 'Hacked Admin',
                'username' => 'admin_pos',
                'roles' => ['admin'],
                'status' => 'active',
            ])
            ->assertStatus(403);
    }

    public function test_manager_cannot_deactivate_admin_user(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$this->adminUser->uid}")
            ->assertStatus(403);

        $this->assertDatabaseHas('users', [
            'uid' => $this->adminUser->uid,
            'status' => 'active',
        ]);
    }

    public function test_cannot_deactivate_last_active_admin(): void
    {
        // Only one admin exists (from setUp). The admin attempts to set their
        // own status to inactive via update -> blocked by the last-admin guard.
        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/users/{$this->adminUser->uid}", [
                'name' => 'Admin POS',
                'username' => 'admin_pos',
                'roles' => ['admin'],
                'status' => 'inactive',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseHas('users', [
            'uid' => $this->adminUser->uid,
            'status' => 'active',
        ]);
    }

    public function test_admin_can_deactivate_admin_when_another_active_admin_exists(): void
    {
        $secondAdmin = User::create([
            'name' => 'Second Admin',
            'username' => 'admin_two',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $secondAdmin->assignRole('admin');

        // Two active admins exist, so deactivating one is allowed.
        $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$secondAdmin->uid}")
            ->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'uid' => $secondAdmin->uid,
            'status' => 'inactive',
        ]);
    }

    public function test_user_cannot_deactivate_self(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/users/{$this->managerUser->uid}")
            ->assertStatus(403);

        $this->assertDatabaseHas('users', [
            'uid' => $this->managerUser->uid,
            'status' => 'active',
        ]);
    }

    public function test_manager_can_still_assign_equal_or_lower_roles(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'New Supervisor',
                'username' => 'new_spv',
                'password' => 'password123',
                'roles' => ['supervisor'],
                'status' => 'active',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.roles.0', 'supervisor');
    }
}
