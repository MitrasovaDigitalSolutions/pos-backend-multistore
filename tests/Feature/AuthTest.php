<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seed roles and permissions for tests
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_health_endpoint_is_public_and_returns_ok(): void
    {
        $this->getJson('/api/v1/health')
            ->assertStatus(200)
            ->assertJsonPath('status', 'ok');
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'email' => 'budi@pos.com',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $user->assignRole('kasir');

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'cashier_budi',
            'password' => 'password',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'access_token',
                'token_type',
                'user' => [
                    'uid',
                    'name',
                    'username',
                    'email',
                    'store_uid',
                    'status',
                    'roles',
                    'permissions',
                ]
            ])
            ->assertJsonPath('user.username', 'cashier_budi')
            ->assertJsonPath('user.roles.0', 'kasir');

        $this->assertContains('create_sales', $response->json('user.permissions'));
        $this->assertContains('view_products', $response->json('user.permissions'));

        $this->assertNotEmpty($response->json('access_token'));
    }

    public function test_user_cannot_login_with_invalid_credentials(): void
    {
        User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'cashier_budi',
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJsonPath('message', 'Username atau password salah.');
    }

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'inactive',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'cashier_budi',
            'password' => 'password',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Akun Anda dinonaktifkan. Silakan hubungi admin.');
    }

    public function test_authenticated_user_can_get_profile(): void
    {
        $user = User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $user->assignRole('kasir');

        $token = $user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me');

        $response->assertStatus(200)
            ->assertJsonPath('user.username', 'cashier_budi');
    }

    public function test_unauthenticated_user_cannot_get_profile(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
    }

    public function test_unauthenticated_request_to_api_returns_json_even_without_accept_header(): void
    {
        $response = $this->get('/api/v1/users');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Unauthenticated.'
            ]);
    }

    public function test_login_is_throttled_after_too_many_attempts(): void
    {
        User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        // 10 attempts per minute are allowed; the 11th must be throttled.
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'username' => 'cashier_budi',
                'password' => 'wrongpassword',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'username' => 'cashier_budi',
            'password' => 'wrongpassword',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Terlalu banyak percobaan login. Coba lagi dalam beberapa saat.');
    }

    public function test_failed_login_is_logged(): void
    {
        $user = User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'cashier_budi',
            'password' => 'wrongpassword',
        ])->assertStatus(401);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'login_failed',
            'user_uid' => $user->uid,
        ]);
    }

    public function test_failed_login_unknown_username_is_logged_without_user(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'username' => 'ghost_user',
            'password' => 'whatever',
        ])->assertStatus(401);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'login_failed',
            'user_uid' => null,
        ]);
    }

    public function test_authenticated_user_can_logout(): void
    {
        $user = User::create([
            'name' => 'Budi Kasir',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        $token = $user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/logout');

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Logout berhasil.');

        // Clear cached auth guards so the container does not reuse the authenticated user instance
        $this->app['auth']->forgetGuards();

        // Attempt to access me again should be unauthenticated
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }
}
