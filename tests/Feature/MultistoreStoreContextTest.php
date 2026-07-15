<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Exercises the X-Store-UID header correlation with endpoint logic while
 * multistore is ENABLED: GET filtering, POST stamping, and cross-store
 * write rejection. Uses Brand (a BelongsToStore model) as the probe.
 *
 * The rest of the suite runs with MULTISTORE_ENABLED=false (see phpunit.xml);
 * this class flips it on in setUp() and restores it in tearDown() so the
 * default stays false for other test classes.
 */
class MultistoreStoreContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('multistore.enabled', true);
        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Config::set('multistore.enabled', false);
        parent::tearDown();
    }

    private function makeAdmin(): User
    {
        $user = User::create([
            'name' => 'Admin',
            'username' => 'admin_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $user->assignRole('admin');

        return $user;
    }

    private function makeStore(string $nama): Store
    {
        return Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => $nama,
            'is_active' => true,
        ]);
    }

    private function makeBrand(string $nama, string $storeUid): Brand
    {
        return Brand::create([
            'nama' => $nama,
            'store_uid' => $storeUid,
        ]);
    }

    public function test_multi_store_user_get_filters_by_header(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $this->makeBrand('Brand A1', $storeA->uid);
        $this->makeBrand('Brand B1', $storeB->uid);

        // Header selects store A -> only A's brands.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->getJson('/api/v1/brands?all=1')
            ->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Brand A1')
            ->assertJsonMissingPath('data.1');

        // Header selects store B -> only B's brands.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeB->uid)
            ->getJson('/api/v1/brands?all=1')
            ->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Brand B1')
            ->assertJsonMissingPath('data.1');
    }

    public function test_multi_store_user_post_stamps_active_store(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        // POST with header A stamps store A (not the user's primary store).
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->postJson('/api/v1/brands', ['nama' => 'Stamped A'])
            ->assertStatus(201);

        $this->assertDatabaseHas('brands', ['nama' => 'Stamped A', 'store_uid' => $storeA->uid]);

        // POST with header B stamps store B.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeB->uid)
            ->postJson('/api/v1/brands', ['nama' => 'Stamped B'])
            ->assertStatus(201);

        $this->assertDatabaseHas('brands', ['nama' => 'Stamped B', 'store_uid' => $storeB->uid]);
    }

    public function test_header_for_unassigned_store_returns_403(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeC = $this->makeStore('Toko C'); // not assigned to the user

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeC->uid)
            ->getJson('/api/v1/brands?all=1')
            ->assertStatus(403);
    }

    public function test_multi_store_user_without_header_returns_400(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        // No header and more than one store -> 400 (header required).
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/brands?all=1')
            ->assertStatus(400);
    }

    public function test_single_store_user_auto_selected_without_header(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $user = $this->makeAdmin();
        $user->stores()->sync([$storeA->uid]); // only one store
        $user->store_uid = $storeA->uid;
        $user->save();

        $this->makeBrand('Brand A1', $storeA->uid);
        $this->makeBrand('Brand B1', $storeB->uid);

        // No header -> single store auto-selected -> only A's brands.
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/brands?all=1')
            ->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Brand A1')
            ->assertJsonMissingPath('data.1');
    }

    public function test_cross_store_update_is_blocked(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $brandB = $this->makeBrand('Brand B1', $storeB->uid);

        // Active store is A; brand B belongs to B. The assertOwns guard
        // rejects the cross-store mutation with 403.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->putJson('/api/v1/brands/' . $brandB->uid, ['nama' => 'Hacked'])
            ->assertStatus(403);

        $this->assertSame('Brand B1', $brandB->fresh()->nama);
    }

    public function test_cross_store_delete_is_blocked(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $brandB = $this->makeBrand('Brand B1', $storeB->uid);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->deleteJson('/api/v1/brands/' . $brandB->uid)
            ->assertStatus(403);

        $this->assertDatabaseHas('brands', ['uid' => $brandB->uid]);
    }

    public function test_cross_store_show_is_blocked(): void
    {
        $storeA = $this->makeStore('Toko A');
        $storeB = $this->makeStore('Toko B');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $brandB = $this->makeBrand('Brand B1', $storeB->uid);

        // GET show of another store's brand must not leak. Route-model
        // binding bypasses the global scope, so assertOwns fires 403.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->getJson('/api/v1/brands/' . $brandB->uid)
            ->assertStatus(403);
    }

    public function test_same_store_update_works(): void
    {
        $storeA = $this->makeStore('Toko A');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$storeA->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $brandA = $this->makeBrand('Brand A1', $storeA->uid);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->putJson('/api/v1/brands/' . $brandA->uid, ['nama' => 'Brand A1 Updated'])
            ->assertStatus(200);

        $this->assertSame('Brand A1 Updated', $brandA->fresh()->nama);
    }
}