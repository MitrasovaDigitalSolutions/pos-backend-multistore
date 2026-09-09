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

    private $store;
    private $admin;
    private $kain;
    private $kancing;
    private $baju;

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
            'tanggal_mulai' => '2026-08-31',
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

    public function test_production_draft_creation_does_not_mutate_stock_nor_post_gl(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction();
        $res->assertStatus(201);
        $res->assertJsonPath('status', 'success');
        $res->assertJsonPath('data.status', 'draft');
        $res->assertJsonPath('data.tanggal_mulai', '2026-08-31');

        // Stok bahan baku dan barang jadi tidak berubah saat draft
        $this->assertSame(100.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(100.0, (float) $this->kancing->fresh()->stok);
        $this->assertSame(100.0, (float) $this->baju->fresh()->stok);

        // Tidak ada StockMovement
        $this->assertDatabaseMissing('stock_movements', [
            'referensi_tipe' => 'production',
        ]);

        // Tidak ada GL journal
        $this->assertDatabaseMissing('general_ledger', [
            'reference_type' => 'production',
        ]);
    }

    public function test_production_draft_can_be_updated(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $createRes = $this->postProduction();
        $prodUid = $createRes->json('data.uid');

        $updateRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/productions/{$prodUid}", [
                'tanggal_mulai' => '2026-09-01',
                'catatan' => 'Catatan revisi',
                'materials' => [
                    ['product_uid' => $this->kain->uid, 'kuantitas' => 15, 'harga_satuan' => 10000],
                ],
                'outputs' => [
                    ['product_uid' => $this->baju->uid, 'kuantitas' => 8, 'hpp_satuan' => 18750],
                ],
            ]);

        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('data.catatan', 'Catatan revisi');
        $updateRes->assertJsonPath('data.tanggal_mulai', '2026-09-01');
        $updateRes->assertJsonPath('data.total_biaya_bahan', 150000);
        $updateRes->assertJsonPath('data.total_qty_output', 8);

        $prod = Production::find($prodUid);
        $this->assertCount(1, $prod->materials);
        $this->assertCount(1, $prod->outputs);
    }

    public function test_production_draft_finalize_completes_and_mutates_stock_and_posts_gl(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $createRes = $this->postProduction();
        $prodUid = $createRes->json('data.uid');

        // Finalize draft
        $finalizeRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$prodUid}/finalize", [
                'tanggal_selesai' => '2026-09-02',
            ]);

        $finalizeRes->assertStatus(200);
        $finalizeRes->assertJsonPath('status', 'success');
        $finalizeRes->assertJsonPath('data.status', 'completed');
        $finalizeRes->assertJsonPath('data.tanggal_selesai', '2026-09-02');

        // Stok bahan baku berkurang
        $this->assertSame(90.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(80.0, (float) $this->kancing->fresh()->stok);

        // Stok barang jadi bertambah
        $baju = $this->baju->fresh();
        $this->assertSame(105.0, (float) $baju->stok);
        $this->assertSame(24000, (int) $baju->harga_beli);
        $this->assertSame(10667, (int) $baju->harga_beli_avg);

        // StockMovement tercatat
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->kain->uid,
            'tipe' => 'production_out',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->baju->uid,
            'tipe' => 'production_in',
        ]);

        // Jurnal GL dibuat (1 debit + 1 credit, balanced = total biaya bahan = 120000)
        $glLines = GeneralLedger::where('reference_type', 'production')
            ->where('reference_uid', $prodUid)
            ->get();
        $this->assertCount(2, $glLines);
        $this->assertSame(120000, (int) $glLines->sum('debit'));
        $this->assertSame(120000, (int) $glLines->sum('credit'));
    }

    public function test_production_draft_finalize_fails_when_stock_is_insufficient(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true, ['stok' => 5]);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        // Create draft berhasil walaupun stok kurang saat itu
        $createRes = $this->postProduction();
        $prodUid = $createRes->json('data.uid');

        // Finalize harus gagal karena stok tidak cukup
        $finalizeRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$prodUid}/finalize");

        $finalizeRes->assertStatus(422);
        $finalizeRes->assertJsonValidationErrors('materials');
    }

    public function test_production_direct_complete_works_when_finalize_flag_is_true(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction([
            'status' => 'completed',
        ]);

        $res->assertStatus(201);
        $res->assertJsonPath('data.status', 'completed');

        // Langsung potong stok & GL
        $this->assertSame(90.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(105.0, (float) $this->baju->fresh()->stok);
    }

    public function test_production_draft_can_be_deleted(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $createRes = $this->postProduction();
        $prodUid = $createRes->json('data.uid');

        $delRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/productions/{$prodUid}");

        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('productions', ['uid' => $prodUid]);
    }

    public function test_production_void_reverses_stock_and_clears_gl(): void
    {
        $this->kain = $this->createProduct('Kain Katun', true);
        $this->kancing = $this->createProduct('Kancing', true);
        $this->baju = $this->createProduct('Kemeja L', false);

        $res = $this->postProduction(['status' => 'completed']);
        $prodUid = $res->json('data.uid');

        $this->assertSame(90.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(105.0, (float) $this->baju->fresh()->stok);

        // Void
        $voidRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$prodUid}/void");

        $voidRes->assertStatus(200);
        $voidRes->assertJsonPath('data.status', 'void');

        // Stok bahan baku kembali & stok barang jadi ditarik
        $this->assertSame(100.0, (float) $this->kain->fresh()->stok);
        $this->assertSame(100.0, (float) $this->baju->fresh()->stok);

        // GL dibersihkan
        $glCount = GeneralLedger::where('reference_type', 'production')
            ->where('reference_uid', $prodUid)
            ->count();
        $this->assertSame(0, $glCount);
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
