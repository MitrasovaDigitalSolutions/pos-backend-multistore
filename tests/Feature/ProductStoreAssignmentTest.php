<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductStoreAssignmentTest extends TestCase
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

    private function makeProduct(): Product
    {
        return Product::create([
            'nama' => 'Produk ' . uniqid(),
            'barcode' => 'BC' . uniqid(),
            'stok' => 10,
            'harga_beli' => 1000,
            'harga_jual' => 1500,
            'margin' => 50,
            'status' => 'active',
        ]);
    }

    public function test_assignment_requires_multistore_enabled(): void
    {
        $admin = $this->makeUser('admin');
        $product = $this->makeProduct();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/products/' . $product->uid . '/stores', [
                'store_uid' => 'whatever',
            ])
            ->assertStatus(409);
    }

    public function test_enabled_mode_assign_list_update_detach(): void
    {
        Config::set('multistore.enabled', true);

        $admin = $this->makeUser('admin');
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'A', 'is_active' => true]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'B', 'is_active' => true]);
        $admin->stores()->syncWithoutDetaching([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $product = $this->makeProduct();

        // Assign product to store B (from the context of store A).
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->postJson('/api/v1/products/' . $product->uid . '/stores', [
                'store_uid' => $storeB->uid,
                'stok' => 5,
                'harga_jual' => 2000,
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeB->uid,
            'stok' => 5,
            'harga_jual' => 2000,
        ]);

        // List assignments for the product -> contains store B.
        $list = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->getJson('/api/v1/products/' . $product->uid . '/stores');

        $list->assertStatus(200);
        $storeUids = collect($list->json())->pluck('store_uid')->all();
        $this->assertContains($storeB->uid, $storeUids);

        // Update price on store B.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->patchJson('/api/v1/products/' . $product->uid . '/stores/' . $storeB->uid, [
                'harga_jual' => 2500,
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeB->uid,
            'harga_jual' => 2500,
        ]);

        // Detach from store B.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->deleteJson('/api/v1/products/' . $product->uid . '/stores/' . $storeB->uid)
            ->assertStatus(200);

        $this->assertDatabaseMissing('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeB->uid,
        ]);
    }

    public function test_bulk_assign_supports_upsert_and_wholesale_fields(): void
    {
        Config::set('multistore.enabled', true);

        $admin = $this->makeUser('admin');
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'A', 'is_active' => true]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'B', 'is_active' => true]);
        $admin->stores()->syncWithoutDetaching([$storeA->uid, $storeB->uid]);
        $admin->store_uid = $storeA->uid;
        $admin->save();

        $product = $this->makeProduct();

        // 1. Initial bulk assign with stock and selling price
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->postJson('/api/v1/products/' . $product->uid . '/stores/bulk', [
                'assignments' => [
                    [
                        'store_uid' => $storeA->uid,
                        'stok' => 20,
                        'harga_jual' => 17000,
                    ],
                    [
                        'store_uid' => $storeB->uid,
                        'stok' => 15,
                        'harga_jual' => 18000,
                    ],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeA->uid,
            'stok' => 20,
            'harga_jual' => 17000,
        ]);

        // 2. Bulk update: modify only wholesale fields without passing stock or harga_jual
        // Stok and harga_jual must NOT be reset to 0 or overwritten.
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->postJson('/api/v1/products/' . $product->uid . '/stores/bulk', [
                'assignments' => [
                    [
                        'store_uid' => $storeA->uid,
                        'is_grosir' => true,
                        'harga_grosir' => 16000,
                        'min_qty_grosir' => 6,
                    ],
                    [
                        'store_uid' => $storeB->uid,
                        'is_grosir' => true,
                        'harga_grosir' => 17500,
                        'min_qty_grosir' => 12,
                    ],
                ],
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeA->uid,
            'stok' => 20,
            'harga_jual' => 17000,
            'is_grosir' => true,
            'harga_grosir' => 16000,
            'min_qty_grosir' => 6,
        ]);

        $this->assertDatabaseHas('product_stores', [
            'product_uid' => $product->uid,
            'store_uid' => $storeB->uid,
            'stok' => 15,
            'harga_jual' => 18000,
            'is_grosir' => true,
            'harga_grosir' => 17500,
            'min_qty_grosir' => 12,
        ]);
    }

    public function test_non_member_cannot_assign_to_store(): void
    {
        Config::set('multistore.enabled', true);

        $manager = $this->makeUser('manajer_toko');
        $storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'A', 'is_active' => true]);
        $storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'B', 'is_active' => true]);
        $manager->stores()->syncWithoutDetaching([$storeA->uid]); // not B
        $manager->store_uid = $storeA->uid;
        $manager->save();

        $product = $this->makeProduct();

        $this->actingAs($manager, 'sanctum')
            ->withHeader('X-Store-UID', $storeA->uid)
            ->postJson('/api/v1/products/' . $product->uid . '/stores', [
                'store_uid' => $storeB->uid,
            ])
            ->assertStatus(403);
    }
}
