<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductPriceLog;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultistoreProductPriceLogTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;
    private Store $storeB;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('multistore.enabled', true);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        $this->seed(UnitSeeder::class);

        $this->storeA = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->storeB = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Cabang Bandung',
            'is_active' => true,
            'is_central' => false,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Multistore',
            'username' => 'admin_multistore_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->storeA->uid,
        ]);
        $this->admin->assignRole('admin');
        $this->admin->stores()->attach([$this->storeA->uid, $this->storeB->uid]);
    }

    protected function tearDown(): void
    {
        Config::set('multistore.enabled', false);
        parent::tearDown();
    }

    private function makeProduct(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'store_uid' => $this->storeA->uid,
            'nama' => 'Produk Test ' . Str::random(5),
            'barcode' => 'PRD-' . Str::random(8),
            'tipe_produk' => 'standar',
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
            'stok' => 0,
            'harga_beli' => 0,
            'harga_beli_avg' => 0,
            'harga_jual' => 50000,
            'margin' => 0,
            'satuan' => 'Pcs',
        ], $overrides));
    }

    public function test_production_completion_logs_hpp_change_in_multistore_mode(): void
    {
        $kain = $this->makeProduct([
            'nama' => 'Kain Combed 24s Maroon',
            'is_raw_material' => true,
            'harga_beli' => 302080,
            'harga_beli_avg' => 302080,
            'harga_jual' => 0,
            'satuan' => 'Kg',
        ]);
        $kainRec = $kain->stockPriceRecord($this->storeA->uid);
        $kainRec->update(['stok' => 10]);

        $kaos = $this->makeProduct([
            'nama' => 'Kaos Combed 24s Maroon - M',
            'is_raw_material' => false,
            'harga_beli' => 29057,
            'harga_beli_avg' => 29057,
            'harga_jual' => 50000,
            'margin' => 72.08,
        ]);
        $kaosRec = $kaos->stockPriceRecord($this->storeA->uid);
        $kaosRec->update(['stok' => 10]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeA->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-12-18',
                'metode_alokasi' => 'flat_average',
                'status' => 'completed',
                'catatan' => 'Batch Test HPP Log',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 1],
                ],
                'outputs' => [
                    ['product_uid' => $kaos->uid, 'kuantitas' => 10, 'reject_kuantitas' => 0],
                ],
            ]);

        $res->assertStatus(201);
        $productionUid = $res->json('data.uid');

        $this->assertDatabaseHas('product_price_logs', [
            'product_uid' => $kaos->uid,
            'store_uid' => $this->storeA->uid,
            'harga_beli_lama' => 29057,
            'harga_beli_baru' => 30208,
            'harga_beli_avg_lama' => 29057,
            'harga_beli_avg_baru' => 29633,
            'sumber' => 'production',
            'referensi_uid' => $productionUid,
        ]);
    }

    public function test_receiving_completion_logs_hpp_change_in_multistore_mode(): void
    {
        $supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->storeA->uid,
            'nama' => 'Supplier Test Multistore',
        ]);

        $produk = $this->makeProduct([
            'nama' => 'Kemeja Workshirt Drill - M',
            'harga_beli' => 40000,
            'harga_beli_avg' => 40000,
            'harga_jual' => 60000,
            'margin' => 50.00,
        ]);
        $rec = $produk->stockPriceRecord($this->storeA->uid);
        $rec->update(['stok' => 10]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeA->uid)
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'nomor_faktur' => 'INV-MS-001',
                'metode_transaksi' => 'credit',
                'items' => [
                    [
                        'product_uid' => $produk->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 50000,
                        'update_harga_jual' => true,
                        'harga_jual_baru' => 75000,
                    ],
                ],
            ]);

        $res->assertStatus(201);
        $receivingUid = $res->json('data.uid');

        $this->assertDatabaseHas('product_price_logs', [
            'product_uid' => $produk->uid,
            'store_uid' => $this->storeA->uid,
            'harga_beli_lama' => 40000,
            'harga_beli_baru' => 50000,
            'harga_beli_avg_lama' => 40000,
            'harga_beli_avg_baru' => 45000,
            'harga_jual_lama' => 60000,
            'harga_jual_baru' => 75000,
            'sumber' => 'receiving',
            'referensi_uid' => $receivingUid,
        ]);
    }

    public function test_manual_store_price_update_logs_and_isolates_by_store(): void
    {
        $produk = $this->makeProduct([
            'nama' => 'Jaket Hoodie Fleece - L',
            'harga_beli' => 50000,
            'harga_beli_avg' => 50000,
            'harga_jual' => 80000,
            'margin' => 60.00,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeA->uid)
            ->patchJson("/api/v1/products/{$produk->uid}/stores/{$this->storeA->uid}", [
                'harga_beli' => 55000,
                'harga_jual' => 90000,
            ])
            ->assertStatus(200);

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeB->uid)
            ->patchJson("/api/v1/products/{$produk->uid}/stores/{$this->storeB->uid}", [
                'harga_beli' => 60000,
                'harga_jual' => 95000,
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('product_price_logs', [
            'product_uid' => $produk->uid,
            'store_uid' => $this->storeA->uid,
            'harga_beli_lama' => 50000,
            'harga_beli_baru' => 55000,
            'harga_jual_lama' => 80000,
            'harga_jual_baru' => 90000,
            'sumber' => 'manual',
        ]);

        $this->assertDatabaseHas('product_price_logs', [
            'product_uid' => $produk->uid,
            'store_uid' => $this->storeB->uid,
            'harga_beli_lama' => 50000,
            'harga_beli_baru' => 60000,
            'harga_jual_lama' => 80000,
            'harga_jual_baru' => 95000,
            'sumber' => 'manual',
        ]);

        // Endpoint itemPriceLogs dengan X-Store-UID toko A hanya mengembalikan log toko A
        $resA = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeA->uid)
            ->getJson("/api/v1/products/{$produk->uid}/price-logs");

        $resA->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.store_uid', $this->storeA->uid)
            ->assertJsonPath('data.0.harga_beli_baru', 55000);

        // Endpoint allPriceLogs dengan filter store_uid toko B mengembalikan log toko B
        $resB = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->storeA->uid)
            ->getJson("/api/v1/products/price-logs?store_uid={$this->storeB->uid}");

        $resB->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.store_uid', $this->storeB->uid)
            ->assertJsonPath('data.0.harga_beli_baru', 60000);
    }
}
