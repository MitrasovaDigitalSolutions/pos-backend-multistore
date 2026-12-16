<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceivingAverageCostTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $user;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);

        $this->store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat Konveksi',
            'alamat' => 'Alamat',
            'status' => 'active',
        ]);

        $this->user = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Konveksi',
            'username' => 'admin_konveksi',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->user->assignRole('admin');
        $this->user->stores()->attach($this->store->uid);

        $this->supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Toko Kain Bandung',
        ]);
    }

    private function createRawMaterial(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'store_uid' => $this->store->uid,
            'nama' => 'Kain Combed 24s Maroon Tua',
            'barcode' => 'KAIN-' . Str::random(6),
            'tipe_produk' => 'standar',
            'status' => 'active',
            'is_raw_material' => true,
            'is_jasa' => false,
            'stok' => 0,
            'harga_beli' => 0,
            'harga_beli_avg' => 0,
            'harga_jual' => 0,
        ], $overrides));
    }

    public function test_first_receiving_sets_exact_average_cost_without_half_price_bug(): void
    {
        $kain = $this->createRawMaterial();

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $this->supplier->uid,
                'nomor_faktur' => 'INV-KAIN-001',
                'metode_transaksi' => 'credit',
                'items' => [
                    [
                        'product_uid' => $kain->uid,
                        'kuantitas' => 25.4,
                        'harga_beli' => 116500,
                    ],
                ],
            ]);

        $res->assertStatus(201);

        $kain->refresh();
        $rec = $kain->stockPriceRecord($this->store->uid);

        $this->assertEqualsWithDelta(25.4, (float) $rec->stok, 0.001);
        $this->assertEquals(116500, (int) $rec->harga_beli);
        $this->assertEquals(116500, (int) $rec->harga_beli_avg);
    }

    public function test_second_receiving_after_partial_consumption_uses_pre_receipt_stock(): void
    {
        $kain = $this->createRawMaterial();

        // Kulakan 1: 25.4 kg @ 116.500
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $this->supplier->uid,
                'nomor_faktur' => 'INV-KAIN-001',
                'metode_transaksi' => 'credit',
                'items' => [
                    [
                        'product_uid' => $kain->uid,
                        'kuantitas' => 25.4,
                        'harga_beli' => 116500,
                    ],
                ],
            ])
            ->assertStatus(201);

        // Simulasi terpakai 22 kg di Batch 1 -> sisa 3.4 kg
        $kain->refresh();
        $rec = $kain->stockPriceRecord($this->store->uid);
        $rec->stok = 3.4;
        $rec->save();

        // Kulakan 2: 21 kg @ 118.000
        // Weighted avg seharusnya round((3.4 * 116500 + 21 * 118000) / 24.4) = round(2874100 / 24.4) = 117791
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $this->supplier->uid,
                'nomor_faktur' => 'INV-KAIN-002',
                'metode_transaksi' => 'credit',
                'items' => [
                    [
                        'product_uid' => $kain->uid,
                        'kuantitas' => 21,
                        'harga_beli' => 118000,
                    ],
                ],
            ])
            ->assertStatus(201);

        $rec->refresh();
        $this->assertEqualsWithDelta(24.4, (float) $rec->stok, 0.001);
        $this->assertEquals(118000, (int) $rec->harga_beli);
        $this->assertEquals(117791, (int) $rec->harga_beli_avg);
    }

    public function test_draft_complete_service_product_receiving_preserves_average_cost(): void
    {
        $jasa = $this->createRawMaterial([
            'nama' => 'Jasa Makloon Cutting',
            'is_raw_material' => false,
            'is_jasa' => true,
            'stok' => 0,
        ]);

        $draftRes = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $this->supplier->uid,
                'nomor_faktur' => 'INV-JASA-001',
                'metode_transaksi' => 'credit',
                'items' => [
                    [
                        'product_uid' => $jasa->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 5000,
                    ],
                ],
            ]);

        $draftRes->assertCreated();
        $uid = $draftRes->json('data.uid');
        $this->assertNotEmpty($uid);

        $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$uid}/complete")
            ->assertOk();

        $jasa->refresh();
        $rec = $jasa->stockPriceRecord($this->store->uid);

        $this->assertEquals(0, (float) $rec->stok);
        $this->assertEquals(5000, (int) $rec->harga_beli);
        $this->assertEquals(5000, (int) $rec->harga_beli_avg);
        $this->assertEquals('completed', StockReceiving::find($uid)->status);
    }
}
