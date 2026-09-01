<?php

namespace Tests\Feature;

use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\Production;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\LedgerPostingService;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->store = \App\Models\Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_prod',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');
    }

    private function createProduct(string $nama, bool $raw, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'category_uid' => null,
            'brand_uid' => null,
            'nama' => $nama,
            'barcode' => 'BRC-' . Str::random(6),
            'stok' => 100,
            'harga_beli' => 10000,
            'harga_jual' => 25000,
            'harga_beli_avg' => 10000,
            'margin' => 150.00,
            'is_grosir' => false,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => $raw,
        ], $overrides));
    }

    private function postProduction(array $overrides = []): TestResponse
    {
        $payload = array_merge([
            'tanggal' => '2026-08-31',
            'catatan' => 'Produksi batch uji',
            'materials' => [
                ['product_uid' => $this->kain->uid, 'kuantitas' => 10, 'harga_satuan' => 10000],
                ['product_uid' => $this->kancing->uid, 'kuantitas' => 20, 'harga_satuan' => 1000],
            ],
            'outputs' => [
                ['product_uid' => $this->baju->uid, 'kuantitas' => 5, 'hpp_satuan' => 24000],
            ],
        ], $overrides);

        return $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', $payload);
    }

    public function test_production_requires_materials_and_outputs(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction(['materials' => []]);
        $res->assertStatus(422);
    }

    public function test_material_must_be_raw_material(): void
    {
        $this->kain = $this->createProduct('Kain Katun', false); // not raw
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction();
        $res->assertStatus(422);
        $res->assertJsonValidationErrors('materials');
    }

    public function test_insufficient_material_stock_fails(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true, ['stok' => 5]);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction();
        $res->assertStatus(422);
        $res->assertJsonValidationErrors('materials');
    }

    public function test_production_completes_and_mutates_stock_and_hpp(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction();
        $res->assertStatus(201);
        $res->assertJsonPath('status', 'success');

        // Nomor produksi terbentuk.
        $this->assertNotNull($res->json('data.nomor_produksi'));

        // Stok bahan baku berkurang.
        $this->assertSame(90.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(80.0, (float) $this->kancing->fresh()->stok);

        // Stok barang jadi bertambah.
        $baju = $this->baju->fresh();
        $this->assertSame(105.0, (float) $baju->stok);
        // harga_beli & avg diupdate dari HPP satuan.
        $this->assertSame(24000, (int) $baju->harga_beli);
        // weighted avg: (100*10000 + 5*24000)/105 = (1000000+120000)/105 = 10666.66
        $this->assertSame(10667, (int) $baju->harga_beli_avg);

        // StockMovement tercatat production_out & production_in.
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->kain->uid,
            'tipe' => 'production_out',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->baju->uid,
            'tipe' => 'production_in',
        ]);

        // Jurnal GL dibuat (1 debit + 1 credit, balanced = total biaya bahan).
        $prod = Production::first();
        $this->assertNotNull($prod);
        $glLines = GeneralLedger::where('reference_type', 'production')
            ->where('reference_uid', $prod->uid)
            ->get();
        $this->assertCount(2, $glLines);
        $this->assertSame(120000, (int) $glLines->sum('debit'));
        $this->assertSame(120000, (int) $glLines->sum('credit'));
    }

    public function test_manual_hpp_override_and_price_update(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false, ['harga_jual' => 25000]);

        $res = $this->postProduction([
            'outputs' => [
                ['product_uid' => $this->baju->uid, 'kuantitas' => 5, 'hpp_satuan' => 30000,
                    'update_harga_jual' => true, 'harga_jual_baru' => 55000],
            ],
        ]);
        $res->assertStatus(201);

        $baju = $this->baju->fresh();
        $this->assertSame(30000, (int) $baju->harga_beli);
        $this->assertSame(55000, (int) $baju->harga_jual);
        // margin = (55000-30000)/30000*100 = 83.33
        $this->assertEqualsWithDelta(83.33, (float) $baju->margin, 0.5);
    }

    public function test_casir_cannot_create_production(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $kasir = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Kasir',
            'username' => 'kasir_prod',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $kasir->assignRole('kasir');

        $res = $this->actingAs($kasir, 'sanctum')->withHeader('X-Store-UID', $this->store->uid)->postJson('/api/v1/productions', [
            'materials' => [['product_uid' => $this->kain->uid, 'kuantitas' => 1, 'harga_satuan' => 10000]],
            'outputs' => [['product_uid' => $this->baju->uid, 'kuantitas' => 1, 'hpp_satuan' => 20000]],
        ]);
        $res->assertStatus(403);
    }
}
