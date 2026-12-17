<?php

namespace Tests\Feature;

use App\Models\BomComponentType;
use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\ProductBom;
use App\Models\Production;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\LedgerPostingService;
use Database\Seeders\BomComponentTypeSeeder;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Database\Seeders\UnitSeeder;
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
        $this->seed(UnitSeeder::class);
        $this->seed(BomComponentTypeSeeder::class);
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
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 115000, 'stok' => 50, 'satuan' => 'Kg']);
        $rib = $this->createProduct('Rib 24s Dongker', true, ['harga_beli' => 125000, 'stok' => 10, 'satuan' => 'Kg']);
        $kaosM = $this->createProduct('Kaos 24s Dongker - Size M', false, ['satuan' => 'Pcs']);
        $kaosL = $this->createProduct('Kaos 24s Dongker - Size L', false, ['satuan' => 'Pcs']);

        $mainDriverType = BomComponentType::where('kode', 'kain_utama')->first();

        // 1. Store BOM for Kaos M
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/products/{$kaosM->uid}/boms", [
                'boms' => [
                    [
                        'material_product_uid' => $kain->uid,
                        'component_type_uid' => $mainDriverType?->uid,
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
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 115000, 'stok' => 50, 'satuan' => 'Kg']);
        $kaosM = $this->createProduct('Kaos 24s Dongker - Size M', false, ['satuan' => 'Pcs']);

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
        $bomRes->assertJsonPath('data.materials.0.satuan', 'Kg');
        $bomRes->assertJsonPath('data.materials.0.stok_cukup', true);

        $expenseCategory = ExpenseCategory::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Ongkos Jahit Konveksi',
            'is_recurring' => false,
        ]);

        // Test calculate-preview (with hpp_satuan = 0 default from frontend form state; biaya tambahan tidak masuk HPP)
        $prevRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', [
                'tanggal_mulai' => '2026-09-09',
                'metode_alokasi' => 'actual_hybrid',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 10, 'harga_satuan' => 115000],
                ],
                'additional_costs' => [
                    [
                        'expense_category_uid' => $expenseCategory->uid,
                        'nama_biaya' => 'Ongkos Jahit 50 pcs',
                        'nominal' => 500000,
                    ],
                ],
                'outputs' => [
                    ['product_uid' => $kaosM->uid, 'kuantitas' => 50, 'hpp_satuan' => 0],
                ],
            ]);

        $prevRes->assertStatus(200);
        // HPP murni bahan = 1.150.000 / 50 pcs = 23.000 / pcs; biaya tambahan 500.000 tercatat terpisah (tidak masuk HPP)
        $prevRes->assertJsonPath('data.total_biaya_bahan', 1150000);
        $prevRes->assertJsonPath('data.total_biaya_tambahan', 500000);
        $prevRes->assertJsonPath('data.total_biaya_bersih', 1150000);
        $prevRes->assertJsonPath('data.outputs.0.hpp_satuan', 23000);
        $prevRes->assertJsonPath('data.outputs.0.recommended_hpp_satuan', 23000);
    }

    public function test_actual_hybrid_multi_size_kaos_allocation(): void
    {
        $kain = $this->createProduct('Kain 24s Dongker', true, ['harga_beli' => 100000, 'stok' => 50, 'satuan' => 'Kg']);
        $kaosS = $this->createProduct('Kaos 24s - Size S', false, ['satuan' => 'Pcs']);
        $kaosXL = $this->createProduct('Kaos 24s - Size XL', false, ['satuan' => 'Pcs']);

        $cashAccount = CashAccount::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Kas Utama Produksi',
            'tipe' => 'cash',
            'saldo' => 1000000,
        ]);
        $expenseCategory = ExpenseCategory::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Ongkos Jahit Makloon',
            'is_recurring' => false,
        ]);

        $mainDriver = BomComponentType::where('kode', 'kain_utama')->first();

        // BOM S = 0.20 kg, BOM XL = 0.30 kg
        ProductBom::create([
            'product_uid' => $kaosS->uid,
            'material_product_uid' => $kain->uid,
            'component_type_uid' => $mainDriver?->uid,
            'kuantitas_standar' => 0.2000,
            'tipe_komponen' => 'kain_utama',
        ]);
        ProductBom::create([
            'product_uid' => $kaosXL->uid,
            'material_product_uid' => $kain->uid,
            'component_type_uid' => $mainDriver?->uid,
            'kuantitas_standar' => 0.3000,
            'tipe_komponen' => 'kain_utama',
        ]);

        // Batch: 10 pcs S & 10 pcs XL
        // Total BOM Weight = (10 * 0.20) + (10 * 0.30) = 2.0 + 3.0 = 5.0 kg (S = 40%, XL = 60%)
        // Input kain riil = 5 kg @ Rp 100.000 = Rp 500.000 (HPP murni bahan)
        // Ongkos Jahit Makloon = Rp 200.000 -> memotong Kas & menjadi Expense resmi (tidak menambah HPP)
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-09-09',
                'metode_alokasi' => 'actual_hybrid',
                'cash_account_uid' => $cashAccount->uid,
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 5, 'harga_satuan' => 100000],
                ],
                'additional_costs' => [
                    [
                        'expense_category_uid' => $expenseCategory->uid,
                        'nama_biaya' => 'Ongkos Jahit Makloon',
                        'nominal' => 200000,
                    ],
                ],
                'outputs' => [
                    ['product_uid' => $kaosS->uid, 'kuantitas' => 10],
                    ['product_uid' => $kaosXL->uid, 'kuantitas' => 10],
                ],
            ]);

        $res->assertStatus(201);
        $prod = Production::with(['outputs', 'additionalCosts.expense'])->latest()->first();

        // Kain (Rp 500.000): S absorbs 40% (Rp 200.000 / 10 = Rp 20.000), XL absorbs 60% (Rp 300.000 / 10 = Rp 30.000)
        // Biaya proses Rp 200.000 tidak masuk HPP -> langsung menjadi Expense & memotong CashAccount
        $outputS = $prod->outputs->firstWhere('product_uid', $kaosS->uid);
        $outputXL = $prod->outputs->firstWhere('product_uid', $kaosXL->uid);

        $this->assertSame(20000, (int) $outputS->hpp_satuan);
        $this->assertSame(30000, (int) $outputXL->hpp_satuan);

        // CashAccount berkurang 200.000 & Expense dibuat
        $cashAccount->refresh();
        $this->assertSame(800000, (int) $cashAccount->saldo);
        $linkedExpense = $prod->additionalCosts->first()->expense;
        $this->assertNotNull($linkedExpense);
        $this->assertSame(200000, (int) $linkedExpense->amount);

        // GL produksi seimbang pada Rp 500.000 (bahan baku) + GL expense seimbang pada Rp 200.000
        $glLines = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $prod->uid)->get();
        $this->assertEquals($glLines->sum('debit'), $glLines->sum('credit'));
        $this->assertEquals(500000, (int) $glLines->sum('debit'));

        $expenseGl = GeneralLedger::where('reference_type', 'expense')->where('reference_uid', $linkedExpense->uid)->get();
        $this->assertCount(2, $expenseGl);
        $this->assertEquals(200000, (int) $expenseGl->sum('debit'));
        $this->assertEquals(200000, (int) $expenseGl->sum('credit'));
    }

    public function test_filter_products_by_has_bom(): void
    {
        $kain = $this->createProduct('Kain Spandex', true);
        $bajuWithBom = $this->createProduct('Baju Renang Dewasa', false);
        $bajuWithoutBom = $this->createProduct('Celana Jeans Standar', false);

        ProductBom::create([
            'product_uid' => $bajuWithBom->uid,
            'material_product_uid' => $kain->uid,
            'kuantitas_standar' => 0.5000,
            'tipe_komponen' => 'kain_utama',
        ]);

        // 1. GET /products?has_bom=true
        $resTrue = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/products?has_bom=1');

        $resTrue->assertStatus(200);
        $itemsTrue = collect($resTrue->json('data.data') ?? $resTrue->json('data') ?? []);
        $this->assertTrue($itemsTrue->contains('uid', $bajuWithBom->uid));
        $this->assertFalse($itemsTrue->contains('uid', $bajuWithoutBom->uid));

        // 2. GET /products?has_bom=false
        $resFalse = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/products?has_bom=0');

        $resFalse->assertStatus(200);
        $itemsFalse = collect($resFalse->json('data.data') ?? $resFalse->json('data') ?? []);
        $this->assertFalse($itemsFalse->contains('uid', $bajuWithBom->uid));
        $this->assertTrue($itemsFalse->contains('uid', $bajuWithoutBom->uid));

        // 3. GET /products/barcode/{barcode}?has_bom=true
        $resBarcode = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/products/barcode/{$bajuWithBom->barcode}?has_bom=1");

        $resBarcode->assertStatus(200);
        $this->assertSame($bajuWithBom->uid, $resBarcode->json('data.0.uid'));

        // 4. GET /products/barcode/{barcode}?has_bom=true on product without BOM
        $resBarcodeMiss = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/products/barcode/{$bajuWithoutBom->barcode}?has_bom=1");

        $resBarcodeMiss->assertStatus(404);
    }
}
