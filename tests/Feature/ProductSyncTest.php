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

class ProductSyncTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashierUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->cashierUser = User::create([
            'name' => 'Cashier',
            'username' => 'cashier_sync',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_sync_returns_all_products_via_cursor(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Product::create([
                'nama' => "Produk $i",
                'barcode' => "BC$i",
                'stok' => 10,
                'harga' => 1000 * $i,
                'status' => 'active',
            ]);
        }

        $fetched = [];
        $afterTs = null;
        $afterUid = null;
        $hasMore = true;

        while ($hasMore) {
            $params = ['limit' => 2];
            if ($afterTs && $afterUid) {
                $params['after_ts'] = $afterTs;
                $params['after_uid'] = $afterUid;
            }

            $res = $this->actingAs($this->cashierUser, 'sanctum')
                ->getJson('/api/v1/products/sync?' . http_build_query($params))
                ->assertOk()
                ->assertJsonPath('success', true);

            foreach ($res->json('data.items') as $item) {
                $fetched[] = $item['uid'];
            }

            $hasMore = $res->json('data.has_more');
            $afterTs = $res->json('data.next_after_ts');
            $afterUid = $res->json('data.next_after_uid');
        }

        $this->assertCount(5, $fetched);
        $this->assertSame(5, count(array_unique($fetched)), 'cursor tidak boleh menghasilkan duplikat');

        // Field yang dibutuhkan dialog checkout offline harus ada di response.
        $first = $res->json('data.items.0');
        $this->assertArrayHasKey('harga', $first);
        $this->assertArrayHasKey('merek', $first);
        $this->assertArrayHasKey('category_uid', $first);
        $this->assertArrayHasKey('brand_uid', $first);
        $this->assertArrayHasKey('category', $first);
        $this->assertArrayHasKey('brand', $first);
    }

    public function test_sync_respects_updated_after(): void
    {
        Product::create([
            'nama' => 'Lama', 'barcode' => 'L1', 'stok' => 5, 'harga' => 1000,
            'status' => 'active', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        Product::create([
            'nama' => 'Baru', 'barcode' => 'B1', 'stok' => 5, 'harga' => 1000,
            'status' => 'active', 'updated_at' => '2026-02-01 00:00:00',
        ]);

        $res = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/products/sync?updated_after=2026-01-01 00:00:00')
            ->assertOk();

        $names = collect($res->json('data.items'))->pluck('nama');
        $this->assertTrue($names->contains('Lama'), 'item dengan timestamp sama dengan watermark harus ikut (>=)');
        $this->assertTrue($names->contains('Baru'));
    }

    public function test_sync_returns_stok_per_store_in_multistore(): void
    {
        Config::set('multistore.enabled', true);

        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true]);
        $admin = User::create([
            'name' => 'Admin', 'username' => 'admin_sync', 'password' => Hash::make('password'),
            'status' => 'active', 'store_uid' => $store->uid,
        ]);
        $admin->assignRole('admin');
        $admin->stores()->sync([$store->uid]);

        // ProductObserver::created otomatis membuat row product_stores (stok 0)
        // untuk semua store aktif — update row itu, jangan create baru.
        $product = Product::create([
            'nama' => 'Aqua', 'barcode' => 'AQ1', 'stok' => 99, 'harga' => 5000, 'status' => 'active',
        ]);
        $product->productStores()->withoutGlobalScope('store')
            ->where('store_uid', $store->uid)
            ->update(['stok' => 7, 'harga_jual' => 5500, 'harga_beli' => 4000]);

        $res = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/products/sync')
            ->assertOk();

        $item = $res->json('data.items.0');
        $this->assertSame(7, $item['stok']);
        $this->assertSame(5500, $item['harga_jual']);

        Config::set('multistore.enabled', false);
    }

    public function test_sync_updated_at_mengikuti_product_stores_di_multistore(): void
    {
        Config::set('multistore.enabled', true);

        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true]);
        $admin = User::create([
            'name' => 'Admin', 'username' => 'admin_sync2', 'password' => Hash::make('password'),
            'status' => 'active', 'store_uid' => $store->uid,
        ]);
        $admin->assignRole('admin');
        $admin->stores()->sync([$store->uid]);

        $product = Product::create([
            'nama' => 'Beras 5kg', 'barcode' => 'BR1', 'stok' => 20, 'harga' => 60000,
            'status' => 'active', 'updated_at' => '2026-01-01 00:00:00',
        ]);

        // Stok berubah hanya di product_stores — products.updated_at tetap di Januari.
        $product->productStores()->withoutGlobalScope('store')
            ->where('store_uid', $store->uid)
            ->update([
                'stok' => 13,
                'updated_at' => '2026-03-01 00:00:00',
            ]);

        // Delta sync watermark Maret harus menangkap produk ini meski
        // products.updated_at-nya Januari (karena stok toko berubah Maret).
        $res = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $store->uid)
            ->getJson('/api/v1/products/sync?updated_after=2026-02-01 00:00:00')
            ->assertOk();

        $items = $res->json('data.items');
        $this->assertCount(1, $items);
        $this->assertSame(13, $items[0]['stok']);
        // updated_at harus dari product_stores (Maret), bukan products (Januari),
        // dan dikonversi ke ISO UTC sama seperti response backend.
        $expectedIso = \Carbon\Carbon::parse('2026-03-01 00:00:00')->toISOString();
        $this->assertSame($expectedIso, $items[0]['updated_at']);

        Config::set('multistore.enabled', false);
    }

    public function test_raw_material_only_pivots_to_central_store(): void
    {
        Config::set('multistore.enabled', true);

        $centralStore = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Gudang Pusat',
            'is_active' => true,
            'is_central' => true,
        ]);

        $branchStore = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Cabang',
            'is_active' => true,
            'is_central' => false,
        ]);

        $rawMaterial = Product::create([
            'nama' => 'Kain Katun Rayon',
            'barcode' => 'RAW-001',
            'stok' => 50,
            'harga' => 25000,
            'is_raw_material' => true,
            'status' => 'active',
        ]);

        $finishedGood = Product::create([
            'nama' => 'Gamis Rayon',
            'barcode' => 'FG-001',
            'stok' => 10,
            'harga' => 125000,
            'is_raw_material' => false,
            'status' => 'active',
        ]);

        // Raw material must exist in central store pivot
        $this->assertTrue(
            $rawMaterial->productStores()->withoutGlobalScope('store')->where('store_uid', $centralStore->uid)->exists()
        );
        // Raw material must NOT exist in branch store pivot
        $this->assertFalse(
            $rawMaterial->productStores()->withoutGlobalScope('store')->where('store_uid', $branchStore->uid)->exists()
        );

        // Finished good must exist in both central and branch store
        $this->assertTrue(
            $finishedGood->productStores()->withoutGlobalScope('store')->where('store_uid', $centralStore->uid)->exists()
        );
        $this->assertTrue(
            $finishedGood->productStores()->withoutGlobalScope('store')->where('store_uid', $branchStore->uid)->exists()
        );

        Config::set('multistore.enabled', false);
    }
}