<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $cashierUser;
    protected Product $activeProduct;
    protected Product $inactiveProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->cashierUser = User::create([
            'name' => 'Cashier Budi',
            'username' => 'cashier_budi',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');

        $this->activeProduct = Product::create([
            'nama' => 'Kopi Sachet',
            'merek' => 'Kapal Api',
            'barcode' => '8991234560012',
            'stok' => 40,
            'harga' => 1500,
            'status' => 'active',
        ]);

        $this->inactiveProduct = Product::create([
            'nama' => 'Susu Kaleng',
            'merek' => 'Bear Brand',
            'barcode' => '8991234560050',
            'stok' => 20,
            'harga' => 9500,
            'status' => 'inactive',
        ]);
    }

    public function test_authenticated_user_can_lookup_active_product_by_barcode(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/{$this->activeProduct->barcode}");

        $response->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Kopi Sachet');
    }

    public function test_cashier_cannot_lookup_inactive_product_by_barcode(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/{$this->inactiveProduct->barcode}");

        $response->assertStatus(403)
            ->assertJsonPath('message', 'Produk tidak aktif.');
    }

    public function test_admin_can_lookup_inactive_product_by_barcode(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/{$this->inactiveProduct->barcode}");

        $response->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Susu Kaleng');
    }

    public function test_lookup_missing_barcode_returns_404(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/9999999999999");

        $response->assertStatus(404)
            ->assertJsonPath('message', 'Produk dengan barcode tersebut tidak ditemukan.');
    }

    public function test_lookup_by_partial_name_case_insensitive(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/kOpI");

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama', 'Kopi Sachet');
    }

    public function test_lookup_by_partial_barcode(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/23456001");

        $response->assertStatus(200)
            ->assertJsonPath('data.0.barcode', '8991234560012');
    }

    public function test_lookup_limit_to_10_items(): void
    {
        // Create 12 more products containing 'Kopi'
        for ($i = 1; $i <= 12; $i++) {
            Product::create([
                'nama' => "Kopi Test {$i}",
                'merek' => 'Test',
                'barcode' => "99912345600{$i}",
                'stok' => 10,
                'harga' => 1000,
                'status' => 'active',
            ]);
        }

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/Kopi");

        $response->assertStatus(200)
            ->assertJsonCount(10, 'data');
    }

    public function test_admin_can_change_product_status(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson("/api/v1/products/{$this->activeProduct->uid}/status", [
                'status' => 'inactive',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'inactive');

        $this->assertEquals('inactive', $this->activeProduct->fresh()->status);
    }

    public function test_cashier_cannot_change_product_status(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->patchJson("/api/v1/products/{$this->activeProduct->uid}/status", [
                'status' => 'inactive',
            ]);

        $response->assertStatus(403);
    }

    public function test_user_without_view_products_cannot_read_products(): void
    {
        $unprivilegedUser = User::create([
            'name' => 'Unprivileged User',
            'username' => 'unprivileged',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);

        // 1. Cannot list products
        $this->actingAs($unprivilegedUser, 'sanctum')
            ->getJson('/api/v1/products')
            ->assertStatus(403);

        // 2. Cannot show product detail
        $this->actingAs($unprivilegedUser, 'sanctum')
            ->getJson("/api/v1/products/{$this->activeProduct->uid}")
            ->assertStatus(403);

        // 3. Cannot barcode lookup
        $this->actingAs($unprivilegedUser, 'sanctum')
            ->getJson("/api/v1/products/barcode/{$this->activeProduct->barcode}")
            ->assertStatus(403);
    }

    public function test_products_sort_by_stock_in_multistore(): void
    {
        \Illuminate\Support\Facades\Config::set('multistore.enabled', true);

        $store = \App\Models\Store::create(['uid' => (string) \Illuminate\Support\Str::uuid(), 'nama' => 'Toko Sort', 'is_active' => true]);
        $this->adminUser->stores()->sync([$store->uid]);

        $p1 = Product::create(['nama' => 'Item Low Stock', 'barcode' => 'S1', 'stok' => 99, 'harga' => 1000, 'status' => 'active']);
        $p2 = Product::create(['nama' => 'Item High Stock', 'barcode' => 'S2', 'stok' => 1, 'harga' => 2000, 'status' => 'active']);

        $p1->productStores()->withoutGlobalScope('store')->where('store_uid', $store->uid)->update(['stok' => 5]);
        $p2->productStores()->withoutGlobalScope('store')->where('store_uid', $store->uid)->update(['stok' => 500]);

        $res = $this->actingAs($this->adminUser, 'sanctum')
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/products?sort_by=stok&sort_order=desc')
            ->assertOk();

        $items = $res->json('data');
        $this->assertGreaterThanOrEqual(2, count($items));
        $this->assertSame('Item High Stock', $items[0]['nama']);
        $this->assertSame(500, $items[0]['stok']);

        // Test sorting via alias 'harga' (Frontend TanStack table accessorKey 'harga')
        $p1->productStores()->withoutGlobalScope('store')->where('store_uid', $store->uid)->update(['harga_jual' => 150000]);
        $p2->productStores()->withoutGlobalScope('store')->where('store_uid', $store->uid)->update(['harga_jual' => 25000]);

        $resHarga = $this->actingAs($this->adminUser, 'sanctum')
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/products?sort_by=harga&sort_order=desc')
            ->assertOk();

        $itemsHarga = $resHarga->json('data');
        $this->assertSame('Item Low Stock', $itemsHarga[0]['nama']);
        $this->assertSame(150000, $itemsHarga[0]['harga_jual']);

        \Illuminate\Support\Facades\Config::set('multistore.enabled', false);
    }
}
