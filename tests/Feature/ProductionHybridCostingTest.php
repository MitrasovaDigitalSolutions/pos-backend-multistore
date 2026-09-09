<?php

namespace Tests\Feature;

use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\ProductBom;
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
use Tests\TestCase;

class ProductionHybridCostingTest extends TestCase
{
    use RefreshDatabase;

    private $store;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->store = \App\Models\Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Pusat Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Konveksi',
            'username' => 'admin_konveksi',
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
            'barcode' => 'BRC-' . Str::random(8),
            'stok' => 100,
            'harga_beli' => 100000,
            'harga_jual' => 150000,
            'harga_beli_avg' => 100000,
            'margin' => 50.00,
            'is_grosir' => false,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => $raw,
        ], $overrides));
    }

    public function test_product_bom_crud_and_copy(): void
    {
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 115000, 'stok' => 50]);
        $rib = $this->createProduct('Rib 24s Dongker', true, ['harga_beli' => 125000, 'stok' => 10]);
        $kaosM = $this->createProduct('Kaos 24s Dongker - Size M', false);
        $kaosL = $this->createProduct('Kaos 24s Dongker - Size L', false);

        // 1. Store BOM for Kaos M
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/products/{$kaosM->uid}/boms", [
                'boms' => [
                    [
                        'material_product_uid' => $kain->uid,
                        'kuantitas_standar' => 0.2200,
                        'tipe_komponen' => 'kain_utama',
                        'toleransi_waste_pct' => 3.0,
                        'catatan' => 'Pola badan & lengan',
                    ],
                    [
                        'material_product_uid' => $rib->uid,
                        'kuantitas_standar' => 0.0090,
                        'tipe_komponen' => 'rib',
                        'toleransi_waste_pct' => 0.0,
                        'catatan' => 'Rib leher',
                    ],
                ],
            ]);

        $res->assertStatus(200);
        $this->assertCount(2, ProductBom::where('product_uid', $kaosM->uid)->get());

        // 2. Get BOM
        $getRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/products/{$kaosM->uid}/boms");

        $getRes->assertStatus(200);
        $getRes->assertJsonPath('data.product_nama', 'Kaos 24s Dongker - Size M');
        $this->assertCount(2, $getRes->json('data.boms'));

        // 3. Copy BOM from Kaos M to Kaos L with 1.10x ratio (10% larger)
        $copyRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/products/{$kaosL->uid}/boms/copy", [
                'source_product_uid' => $kaosM->uid,
                'ratio' => 1.10,
            ]);

        $copyRes->assertStatus(200);
        $lBoms = ProductBom::where('product_uid', $kaosL->uid)->get();
        $this->assertCount(2, $lBoms);
        $kainL = $lBoms->firstWhere('material_product_uid', $kain->uid);
        $this->assertEquals(0.2420, (float) $kainL->kuantitas_standar);
    }

    public function test_calculate_bom_and_preview_endpoints(): void
    {
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 115000, 'stok' => 50]);
        $kaosM = $this->createProduct('Kaos 24s Dongker - Size M', false);

        // Setup BOM: 0.20 kg kain per pcs
        ProductBom::create([
            'product_uid' => $kaosM->uid,
            'material_product_uid' => $kain->uid,
            'kuantitas_standar' => 0.2000,
            'tipe_komponen' => 'kain_utama',
            'toleransi_waste_pct' => 0.0,
        ]);

        // Test calculate-bom: 50 pcs output -> needs 10 kg
        $bomRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-bom', [
                'outputs' => [
                    ['product_uid' => $kaosM->uid, 'kuantitas' => 50],
                ],
            ]);

        $bomRes->assertStatus(200);
        $bomRes->assertJsonPath('data.materials.0.material_product_uid', $kain->uid);
        $bomRes->assertJsonPath('data.materials.0.total_kebutuhan', 10);
        $bomRes->assertJsonPath('data.materials.0.stok_cukup', true);

        // Test calculate-preview
        $prevRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', [
                'tanggal_mulai' => '2026-09-09',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 10, 'harga_satuan' => 115000],
                ],
                'additional_costs' => [
                    ['kategori' => 'btkl_jahit', 'nama_biaya' => 'Ongkos Jahit 50 pcs', 'nominal' => 500000],
                ],
                'outputs' => [
                    ['product_uid' => $kaosM->uid, 'kuantitas' => 50],
                ],
            ]);

        $prevRes->assertStatus(200);
        // Total cost = 1.150.000 (bahan) + 500.000 (jahit) = 1.650.000 / 50 pcs = 33.000 / pcs
        $prevRes->assertJsonPath('data.total_biaya_bersih', 1650000);
        $prevRes->assertJsonPath('data.outputs.0.hpp_satuan', 33000);
    }

    public function test_actual_hybrid_multi_size_kaos_allocation(): void
    {
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 100000, 'stok' => 50]);
        $kaosS = $this->createProduct('Kaos 24s - Size S', false);
        $kaosXL = $this->createProduct('Kaos 24s - Size XL', false);

        // BOM S = 0.20 kg, BOM XL = 0.30 kg
        ProductBom::create([
            'product_uid' => $kaosS->uid,
            'material_product_uid' => $kain->uid,
            'kuantitas_standar' => 0.2000,
            'tipe_komponen' => 'kain_utama',
        ]);
        ProductBom::create([
            'product_uid' => $kaosXL->uid,
            'material_product_uid' => $kain->uid,
            'kuantitas_standar' => 0.3000,
            'tipe_komponen' => 'kain_utama',
        ]);

        // Batch: 10 pcs S & 10 pcs XL
        // Total BOM Weight = (10 * 0.20) + (10 * 0.30) = 2.0 + 3.0 = 5.0 kg (S = 40%, XL = 60%)
        // Input kain riil = 5 kg @ Rp 100.000 = Rp 500.000
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-09-09',
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 5, 'harga_satuan' => 100000],
                ],
                'outputs' => [
                    ['product_uid' => $kaosS->uid, 'kuantitas' => 10],
                    ['product_uid' => $kaosXL->uid, 'kuantitas' => 10],
                ],
            ]);

        $res->assertStatus(201);
        $prod = Production::with('outputs')->latest()->first();

        $outputS = $prod->outputs->firstWhere('product_uid', $kaosS->uid);
        $outputXL = $prod->outputs->firstWhere('product_uid', $kaosXL->uid);

        // S absorbs 40% (Rp 200.000 / 10 = Rp 20.000/pcs)
        // XL absorbs 60% (Rp 300.000 / 10 = Rp 30.000/pcs)
        $this->assertSame(20000, (int) $outputS->hpp_satuan);
        $this->assertSame(30000, (int) $outputXL->hpp_satuan);

        // GL is balanced
        $glLines = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $prod->uid)->get();
        $this->assertEquals($glLines->sum('debit'), $glLines->sum('credit'));
        $this->assertEquals(500000, (int) $glLines->sum('debit'));
    }

    public function test_restan_return_and_byproduct_nrv_credit(): void
    {
        $kainPoplin = $this->createProduct('Kain Poplin Putih', true, ['harga_beli' => 90000, 'stok' => 30]);
        $kemeja = $this->createProduct('Kemeja Anak', false);
        $scrunchie = $this->createProduct('Scrunchie Perca', false, ['harga_jual' => 5000]);

        // Input 25 kg Kain Poplin, tapi ada 5 kg Restan Kembali ke gudang
        // Gross Material = 25 * 90.000 = Rp 2.250.000
        // Restan Credit = 5 * 90.000 = Rp 450.000
        // By-Product Scrunchie (10 pcs): Jual 5.000, Biaya Jahit 1.500 -> NRV Credit = 10 * 3.500 = Rp 35.000
        // Upah Jahit Kemeja = Rp 600.000
        // Net Kemeja Cost = (2.250.000 - 450.000 - 35.000) + 600.000 = Rp 2.365.000 / 50 pcs = Rp 47.300 / pcs
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-09-09',
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kainPoplin->uid, 'kuantitas' => 25, 'harga_satuan' => 90000, 'tipe' => 'bahan_terpakai'],
                    ['product_uid' => $kainPoplin->uid, 'kuantitas' => 5, 'harga_satuan' => 90000, 'tipe' => 'restan_kembali'],
                ],
                'additional_costs' => [
                    ['kategori' => 'btkl_jahit', 'nama_biaya' => 'Jahit Kemeja 50 pcs', 'nominal' => 600000],
                ],
                'outputs' => [
                    ['product_uid' => $kemeja->uid, 'kuantitas' => 50, 'tipe_output' => 'grade_a'],
                    ['product_uid' => $scrunchie->uid, 'kuantitas' => 10, 'tipe_output' => 'by_product', 'harga_estimasi_jual' => 5000, 'biaya_tambahan_pisah' => 1500],
                ],
            ]);

        $res->assertStatus(201);
        $prod = Production::with(['outputs', 'materials'])->latest()->first();

        // Stok kain: 30 - 25 + 5 = 10 kg
        $this->assertEquals(10.0, (float) $kainPoplin->fresh()->stok);

        $outKemeja = $prod->outputs->firstWhere('product_uid', $kemeja->uid);
        $outScrunchie = $prod->outputs->firstWhere('product_uid', $scrunchie->uid);

        $this->assertSame(47300, (int) $outKemeja->hpp_satuan);
        $this->assertSame(5000, (int) $outScrunchie->hpp_satuan);

        // GL balance check
        $glLines = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $prod->uid)->get();
        $this->assertEquals($glLines->sum('debit'), $glLines->sum('credit'));
    }

    public function test_spoilage_grading_grade_b_and_scrap(): void
    {
        $taslan = $this->createProduct('Kain Taslan Parka', true, ['harga_beli' => 50000, 'stok' => 100]);
        $parkaA = $this->createProduct('Jaket Parka Grade A', false);
        $parkaB = $this->createProduct('Jaket Parka Grade B', false, ['harga_jual' => 45000]);
        $scrap = $this->createProduct('Scrap Rusak Total', false);

        // Batch 100 pcs: 90 Grade A, 8 Grade B (NRV Rp 45.000), 2 Scrap (Rp 0)
        // Total Material: 100 yard * 50.000 = Rp 5.000.000
        // Direct Labor: Rp 3.500.000
        // Total Gross Batch = Rp 8.500.000
        // Grade B absorbs: 8 * 45.000 = Rp 360.000
        // Scrap absorbs: 0
        // Grade A absorbs: (8.500.000 - 360.000) / 90 = Rp 90.444,44 -> Rp 90.444 / pcs
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-09-09',
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $taslan->uid, 'kuantitas' => 100, 'harga_satuan' => 50000],
                ],
                'additional_costs' => [
                    ['kategori' => 'btkl_jahit', 'nama_biaya' => 'Jahit Parka', 'nominal' => 3500000],
                ],
                'outputs' => [
                    ['product_uid' => $parkaA->uid, 'kuantitas' => 90, 'tipe_output' => 'grade_a'],
                    ['product_uid' => $parkaB->uid, 'kuantitas' => 8, 'tipe_output' => 'grade_b', 'harga_estimasi_jual' => 45000],
                    ['product_uid' => $scrap->uid, 'kuantitas' => 2, 'tipe_output' => 'scrap'],
                ],
            ]);

        $res->assertStatus(201);
        $prod = Production::with('outputs')->latest()->first();

        $outA = $prod->outputs->firstWhere('product_uid', $parkaA->uid);
        $outB = $prod->outputs->firstWhere('product_uid', $parkaB->uid);
        $outScrap = $prod->outputs->firstWhere('product_uid', $scrap->uid);

        $this->assertSame(90444, (int) $outA->hpp_satuan);
        $this->assertSame(45000, (int) $outB->hpp_satuan);
        $this->assertSame(0, (int) $outScrap->hpp_satuan);

        // GL balance check
        $glLines = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $prod->uid)->get();
        $this->assertEquals($glLines->sum('debit'), $glLines->sum('credit'));
    }
}
