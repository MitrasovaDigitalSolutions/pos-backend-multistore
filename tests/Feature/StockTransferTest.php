<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Exercises the 2-step stock transfer flow (Pusat → Cabang):
 * create draft → finalize (decrement source) → receive (increment destination).
 * Also covers cancel, insufficient stock, non-central rejection, and visibility.
 */
class StockTransferTest extends TestCase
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
            'username' => 'admin_'.uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $user->assignRole('admin');

        return $user;
    }

    private function makeStore(string $nama, bool $isCentral = false): Store
    {
        return Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => $nama,
            'is_active' => true,
            'is_central' => $isCentral,
        ]);
    }

    private function makeProduct(string $nama, float $stok, string $storeUid): Product
    {
        $product = Product::create([
            'nama' => $nama,
            'barcode' => '200'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
            'stok' => 0,
            'harga_beli' => 10000,
            'harga_jual' => 15000,
            'harga_beli_avg' => 10000,
            'status' => 'active',
        ]);

        // ponytail: ProductObserver sudah mendistribusikan pivot ke semua store aktif
        // saat multistore enabled, jadi updateOrCreate (bukan create) biar tidak duplikat.
        ProductStore::withoutGlobalScope('store')->updateOrCreate(
            ['product_uid' => $product->uid, 'store_uid' => $storeUid],
            [
                'stok' => $stok,
                'harga_beli' => 10000,
                'harga_jual' => 15000,
                'harga_beli_avg' => 10000,
                'margin' => 50,
                'status' => 'active',
            ]
        );

        return $product;
    }

    public function test_pusat_can_create_transfer_draft(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Kopi Hitam', 100, $pusat->uid);

        $response = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 10],
                ],
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('stock_transfers', [
            'store_uid_source' => $pusat->uid,
            'store_uid_destination' => $cabang->uid,
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('stock_transfer_items', [
            'product_uid' => $product->uid,
            'kuantitas' => 10,
        ]);

        // Stock unchanged in draft
        $this->assertEquals(100, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));
    }

    public function test_branch_to_branch_transfer_allowed(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');
        $cabang2 = $this->makeStore('Cabang 2');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid, $cabang2->uid]);
        $admin->store_uid = $cabang->uid;
        $admin->save();

        $product = $this->makeProduct('Kopi Hitam', 100, $cabang->uid);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang2->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 10],
                ],
            ])
            ->assertStatus(201);
    }

    public function test_finalize_decrements_source_stock(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Teh Botol', 50, $pusat->uid);

        $transfer = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 20],
                ],
            ]);

        $transfer->assertStatus(201);
        $transferUid = $transfer->json('data.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(200);

        $this->assertEquals(30, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));
        $this->assertDatabaseHas('stock_transfers', ['uid' => $transferUid, 'status' => 'sent']);
        $this->assertDatabaseHas('stock_movements', [
            'store_uid' => $pusat->uid,
            'product_uid' => $product->uid,
            'tipe' => 'transfer_out',
            'referensi_tipe' => 'stock_transfer',
            'referensi_uid' => $transferUid,
        ]);
    }

    public function test_receive_increments_destination_stock(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Gula Pasir', 100, $pusat->uid);

        // Create + finalize
        $transfer = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 30],
                ],
            ])
            ->assertStatus(201);
        $transferUid = $transfer->json('data.uid');
        $itemUid = $transfer->json('data.items.0.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(200);

        // Receive at destination (header = cabang)
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/items/{$itemUid}/receive", ['status' => 'received'])
            ->assertStatus(200);

        // Source decreased by 30
        $this->assertEquals(70, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));

        // Destination increased by 30 (product_stores row auto-created)
        $destStock = ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $cabang->uid)->value('stok');
        $this->assertEquals(30, (float) $destStock);

        $this->assertDatabaseHas('stock_transfers', ['uid' => $transferUid, 'status' => 'finished']);
        $this->assertDatabaseHas('stock_movements', [
            'store_uid' => $cabang->uid,
            'product_uid' => $product->uid,
            'tipe' => 'transfer_in',
            'referensi_tipe' => 'stock_transfer',
            'referensi_uid' => $transferUid,
        ]);
    }

    /** Receive: HPP tujuan = weighted avg, harga beli/jual/margin tujuan TIDAK ditimpa. */
    public function test_receive_updates_destination_avg_without_overwriting_prices(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Gula Pasir', 100, $pusat->uid); // harga_beli pusat 10000

        // Cabang sudah punya pivot dengan harga sendiri (beda dari pusat).
        ProductStore::withoutGlobalScope('store')->updateOrCreate(
            ['product_uid' => $product->uid, 'store_uid' => $cabang->uid],
            [
                'stok' => 40,
                'harga_beli' => 8000,
                'harga_jual' => 12000,
                'harga_beli_avg' => 8000,
                'margin' => 50,
                'status' => 'active',
            ]
        );

        $transfer = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 10],
                ],
            ])
            ->assertStatus(201);
        $transferUid = $transfer->json('data.uid');
        $itemUid = $transfer->json('data.items.0.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(200);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/items/{$itemUid}/receive", ['status' => 'received'])
            ->assertStatus(200);

        $dest = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $product->uid)
            ->where('store_uid', $cabang->uid)
            ->first();

        // avg = (40 × 8000 + 10 × 10000) / 50 = 8400
        $this->assertEquals(50, (float) $dest->stok);
        $this->assertEquals(8400, (int) $dest->harga_beli_avg);
        // harga milik toko tujuan tidak ikut tertimpa harga pusat.
        $this->assertEquals(8000, (int) $dest->harga_beli);
        $this->assertEquals(12000, (int) $dest->harga_jual);
        $this->assertEquals(50, (int) $dest->margin);
    }

    public function test_cancel_restores_source_stock(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Minyak Goreng', 80, $pusat->uid);

        $transferUid = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 25],
                ],
            ])
            ->assertStatus(201)
            ->json('data.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(200);

        // Stock decreased
        $this->assertEquals(55, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));

        // Cancel
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/cancel", ['alasan' => 'Salah jumlah'])
            ->assertStatus(200);

        // Stock restored
        $this->assertEquals(80, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));
        $this->assertDatabaseHas('stock_transfers', ['uid' => $transferUid, 'status' => 'cancelled']);
    }

    public function test_finalize_insufficient_stock_returns_422(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Beras', 10, $pusat->uid);

        $transferUid = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 50],
                ],
            ])
            ->assertStatus(201)
            ->json('data.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(422);

        // Stock unchanged
        $this->assertEquals(10, (float) ProductStore::withoutGlobalScope('store')->where('product_uid', $product->uid)->where('store_uid', $pusat->uid)->value('stok'));
        $this->assertDatabaseHas('stock_transfers', ['uid' => $transferUid, 'status' => 'draft']);
    }

    public function test_transfer_visible_to_both_source_and_destination(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Garam', 200, $pusat->uid);

        $transferUid = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 15],
                ],
            ])
            ->assertStatus(201)
            ->json('data.uid');

        // Source can see it
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->getJson('/api/v1/inventory/stock-transfers')
            ->assertStatus(200)
            ->assertJsonPath('data.0.uid', $transferUid);

        // Destination can see it
        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->getJson('/api/v1/inventory/stock-transfers')
            ->assertStatus(200)
            ->assertJsonPath('data.0.uid', $transferUid);
    }

    public function test_transfer_does_not_post_gl_lines(): void
    {
        $pusat = $this->makeStore('Pusat', true);
        $cabang = $this->makeStore('Cabang');

        $admin = $this->makeAdmin();
        $admin->stores()->sync([$pusat->uid, $cabang->uid]);
        $admin->store_uid = $pusat->uid;
        $admin->save();

        $product = $this->makeProduct('Kecap', 100, $pusat->uid);

        $transfer = $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $cabang->uid,
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 10],
                ],
            ])
            ->assertStatus(201);
        $transferUid = $transfer->json('data.uid');
        $itemUid = $transfer->json('data.items.0.uid');

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $pusat->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize")
            ->assertStatus(200);

        $this->actingAs($admin, 'sanctum')
            ->withHeader('X-Store-UID', $cabang->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/items/{$itemUid}/receive", ['status' => 'received'])
            ->assertStatus(200);

        // No GL lines for transfer movements (only adjustment/opname post GL)
        $this->assertDatabaseMissing('general_ledger', [
            'reference_type' => 'stock_movement',
        ]);
    }
}
