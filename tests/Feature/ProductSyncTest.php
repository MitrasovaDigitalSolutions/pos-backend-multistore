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
}