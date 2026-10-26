<?php

namespace Tests\Feature;

use App\Models\AppLicense;
use App\Models\CashAccount;
use App\Models\CompoundedItem;
use App\Models\CompoundedItemIngredient;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductUnitConversion;
use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LicenseClientService;
use App\Services\SaleService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PharmacyPresetTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        config(['licensing.bypass' => false]);
        $this->seed(RolePermissionSeeder::class);

        CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);

        $this->store = Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Apotek Uji',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->user = User::factory()->create([
            'username' => 'apoteker_test',
            'store_uid' => $this->store->uid,
        ]);
        $this->user->stores()->syncWithoutDetaching([$this->store->uid]);

        AppLicense::create([
            'license_key' => 'LIC-PHARMACY-TEST',
            'license_secret' => 'secret',
            'business_type' => 'pharmacy',
            'status' => 'active',
            'active_addons' => ['purchasing'],
        ]);
        app(LicenseClientService::class)->clearLicenseCache();
    }

    public function test_batch_creation_and_listing(): void
    {
        $product = Product::create([
            'nama' => 'Paracetamol 500mg',
            'stok' => 100,
            'harga_jual' => 5000,
            'status' => 'active',
        ]);

        // Create Batch
        $createRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/pharmacy/products/{$product->uid}/batches", [
                'batch_number' => 'BATCH-001',
                'expired_date' => '2027-12-31',
                'initial_stock' => 50,
                'current_stock' => 50,
                'buy_price' => 2500,
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.batch_number', 'BATCH-001')
            ->assertJsonPath('data.store_uid', $this->store->uid);

        $batchUid = $createRes->json('data.uid');

        // Update Batch
        $updateRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/pharmacy/batches/{$batchUid}", [
                'batch_number' => 'BATCH-001-REV',
                'current_stock' => 45,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.batch_number', 'BATCH-001-REV')
            ->assertJsonPath('data.current_stock', 45);

        // List Batches
        $listRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/pharmacy/products/{$product->uid}/batches");

        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.batch_number', 'BATCH-001-REV');
    }

    public function test_unit_conversion_crud(): void
    {
        $product = Product::create([
            'nama' => 'Amoxicillin 500mg',
            'stok' => 200,
            'harga_jual' => 1000,
            'status' => 'active',
        ]);

        // Create Unit Conversion (1 Box = 10 Strip)
        $storeRes = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/pharmacy/products/{$product->uid}/units", [
                'unit_name' => 'Box',
                'multiplier' => 10,
                'selling_price' => 9500,
            ]);

        $storeRes->assertStatus(201)
            ->assertJsonPath('data.unit_name', 'Box')
            ->assertJsonPath('data.multiplier', 10);

        $conversionUid = $storeRes->json('data.uid');

        // List
        $listRes = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/pharmacy/products/{$product->uid}/units");

        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Delete
        $delRes = $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/pharmacy/units/{$conversionUid}");

        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('product_unit_conversions', ['uid' => $conversionUid]);
    }

    public function test_pharmacy_checkout_with_fefo_batch_allocation(): void
    {
        $this->user->givePermissionTo('create_sales');

        $product = Product::create([
            'nama' => 'Ibuprofen 400mg',
            'stok' => 15,
            'harga' => 10000,
            'harga_jual' => 10000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $product->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 10000,
            'stok' => 15,
        ]);

        // Batch A: expires earlier, stock 5
        $batchA = ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BATCH-A',
            'expired_date' => '2026-11-01',
            'initial_stock' => 5,
            'current_stock' => 5,
            'status' => 'active',
        ]);

        // Batch B: expires later, stock 10
        $batchB = ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BATCH-B',
            'expired_date' => '2027-01-01',
            'initial_stock' => 10,
            'current_stock' => 10,
            'status' => 'active',
        ]);

        // Checkout 7 units via SaleService
        $req = Request::create('/api/v1/transactions', 'POST', [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 70000,
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'quantity' => 7,
                ],
            ],
        ]);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        // Batch A stock should be 0 and status 'depleted'
        $batchA->refresh();
        $this->assertEquals(0, (float) $batchA->current_stock);
        $this->assertEquals('depleted', $batchA->status);

        // Batch B stock should be 8 and status 'active'
        $batchB->refresh();
        $this->assertEquals(8, (float) $batchB->current_stock);
        $this->assertEquals('active', $batchB->status);

        // Assert 2 SaleItemBatch records: 5 from batch A, 2 from batch B
        $sale = Sale::latest()->first();
        $saleItem = $sale->items->first();

        $batchesAllocated = SaleItemBatch::where('sale_item_uid', $saleItem->uid)->get();
        $this->assertCount(2, $batchesAllocated);

        $allocA = $batchesAllocated->firstWhere('product_batch_uid', $batchA->uid);
        $allocB = $batchesAllocated->firstWhere('product_batch_uid', $batchB->uid);

        $this->assertNotNull($allocA);
        $this->assertEquals(5, (float) $allocA->quantity);

        $this->assertNotNull($allocB);
        $this->assertEquals(2, (float) $allocB->quantity);
    }

    public function test_prescription_payload_saved_during_checkout(): void
    {
        $this->user->givePermissionTo('create_sales');

        $product = Product::create([
            'nama' => 'Antibiotik Khusus',
            'stok' => 10,
            'harga' => 25000,
            'harga_jual' => 25000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $product->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 25000,
            'stok' => 10,
        ]);

        $req = Request::create('/api/v1/transactions', 'POST', [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 25000,
            'items' => [
                [
                    'product_uid' => $product->uid,
                    'quantity' => 1,
                ],
            ],
            'prescription' => [
                'doctor_name' => 'dr. Budi Santoso, Sp.A',
                'doctor_sip' => 'SIP/123/2026',
                'patient_name' => 'Ananda Siti',
                'patient_age' => 8,
                'patient_address' => 'Jl. Merdeka No. 45',
                'prescription_date' => '2026-10-26',
                'notes' => '3x sehari 1 sendok teh sesudah makan',
                'tuslah_fee' => 2000,
                'embalase_fee' => 1000,
            ],
        ]);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        $sale = Sale::latest()->first();
        $this->assertNotNull($sale->prescription);
        $this->assertEquals('dr. Budi Santoso, Sp.A', $sale->prescription->doctor_name);
        $this->assertEquals('Ananda Siti', $sale->prescription->patient_name);
        $this->assertEquals(8, $sale->prescription->patient_age);
        $this->assertEquals(2000, (float) $sale->prescription->tuslah_fee);
        $this->assertEquals(1000, (float) $sale->prescription->embalase_fee);

        // Check index & show endpoints for prescriptions
        $indexRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/prescriptions?search=Budi');

        $indexRes->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $showRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/pharmacy/prescriptions/{$sale->prescription->uid}");

        $showRes->assertStatus(200)
            ->assertJsonPath('data.doctor_name', 'dr. Budi Santoso, Sp.A')
            ->assertJsonPath('data.sale.uid', $sale->uid);
    }

    public function test_pharmacy_checkout_with_compounded_medicine_deducts_ingredients_stock_fefo(): void
    {
        $this->user->givePermissionTo('create_sales');

        $paracetamol = Product::create([
            'nama' => 'Paracetamol 500mg',
            'stok' => 20,
            'harga' => 1000,
            'harga_jual' => 1000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $paracetamol->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 1000,
            'stok' => 20,
        ]);

        $batchP1 = ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $paracetamol->uid,
            'batch_number' => 'PCT-BATCH-1',
            'expired_date' => '2026-11-01',
            'initial_stock' => 3,
            'current_stock' => 3,
            'status' => 'active',
        ]);
        $batchP2 = ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $paracetamol->uid,
            'batch_number' => 'PCT-BATCH-2',
            'expired_date' => '2026-12-01',
            'initial_stock' => 17,
            'current_stock' => 17,
            'status' => 'active',
        ]);

        $ctm = Product::create([
            'nama' => 'CTM 4mg',
            'stok' => 20,
            'harga' => 500,
            'harga_jual' => 500,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $ctm->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 500,
            'stok' => 20,
        ]);

        $batchC1 = ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $ctm->uid,
            'batch_number' => 'CTM-BATCH-1',
            'expired_date' => '2026-11-15',
            'initial_stock' => 5,
            'current_stock' => 5,
            'status' => 'active',
        ]);

        // Standalone product for regular checkout item
        $vitc = Product::create([
            'nama' => 'Vitamin C 50mg',
            'stok' => 10,
            'harga' => 2000,
            'harga_jual' => 2000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $vitc->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 2000,
            'stok' => 10,
        ]);

        $req = Request::create('/api/v1/transactions', 'POST', [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 20000,
            'items' => [
                [
                    'product_uid' => $vitc->uid,
                    'quantity' => 1,
                ],
            ],
            'compounded_items' => [
                [
                    'nama_racikan' => 'Puyer Flu & Batuk',
                    'jenis_racikan' => 'puyer',
                    'jumlah_kemasan' => 10,
                    'aturan_pakai' => '3x1 bungkus sesudah makan',
                    'tuslah_fee' => 3000,
                    'embalase_fee' => 2000,
                    'total_harga' => 12500,
                    'ingredients' => [
                        [
                            'product_uid' => $paracetamol->uid,
                            'kuantitas' => 5,
                            'dosis_per_kemasan' => '0.5 tablet',
                            'harga_satuan' => 1000,
                            'subtotal' => 5000,
                        ],
                        [
                            'product_uid' => $ctm->uid,
                            'kuantitas' => 5,
                            'dosis_per_kemasan' => '0.5 tablet',
                            'harga_satuan' => 500,
                            'subtotal' => 2500,
                        ],
                    ],
                ],
            ],
        ]);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        // Assert CompoundedItem and Ingredients created
        $sale = Sale::latest()->first();
        $this->assertCount(1, $sale->compoundedItems);
        $compoundedItem = $sale->compoundedItems->first();
        $this->assertEquals('Puyer Flu & Batuk', $compoundedItem->nama_racikan);
        $this->assertEquals('puyer', $compoundedItem->jenis_racikan);
        $this->assertEquals(10, $compoundedItem->jumlah_kemasan);
        $this->assertEquals(3000, (float) $compoundedItem->tuslah_fee);
        $this->assertEquals(2000, (float) $compoundedItem->embalase_fee);
        $this->assertEquals(12500, (float) $compoundedItem->total_harga);
        $this->assertNull($compoundedItem->prescription_uid);

        $this->assertCount(2, $compoundedItem->ingredients);

        // Assert Paracetamol batches & stock depleted
        $batchP1->refresh();
        $batchP2->refresh();
        $this->assertEquals(0, (float) $batchP1->current_stock);
        $this->assertEquals('depleted', $batchP1->status);
        $this->assertEquals(15, (float) $batchP2->current_stock);
        $this->assertEquals(15, (float) $paracetamol->storeRecord($this->store->uid)->stok);

        // Assert CTM batch & stock depleted
        $batchC1->refresh();
        $this->assertEquals(0, (float) $batchC1->current_stock);
        $this->assertEquals('depleted', $batchC1->status);
        $this->assertEquals(15, (float) $ctm->storeRecord($this->store->uid)->stok);

        // Verify API endpoints for compounded items
        $indexRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/compounded-items?search=Puyer');

        $indexRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_racikan', 'Puyer Flu & Batuk');

        $showRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/pharmacy/compounded-items/{$compoundedItem->uid}");

        $showRes->assertStatus(200)
            ->assertJsonPath('data.nama_racikan', 'Puyer Flu & Batuk')
            ->assertJsonCount(2, 'data.ingredients');
    }

    public function test_pharmacy_checkout_with_compounded_medicine_and_optional_prescription_header(): void
    {
        $this->user->givePermissionTo('create_sales');

        $paracetamol = Product::create([
            'nama' => 'Paracetamol Syrup',
            'stok' => 10,
            'harga' => 15000,
            'harga_jual' => 15000,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => false,
        ]);
        $paracetamol->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 15000,
            'stok' => 10,
        ]);

        $req = Request::create('/api/v1/transactions', 'POST', [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 20000,
            'items' => [
                [
                    'product_uid' => $paracetamol->uid,
                    'quantity' => 1,
                ],
            ],
            'prescription' => [
                'doctor_name' => 'dr. Hendra',
                'patient_name' => 'Doni',
            ],
            'compounded_items' => [
                [
                    'nama_racikan' => 'Racikan Sirup Parasetamol',
                    'jenis_racikan' => 'sirup',
                    'jumlah_kemasan' => 1,
                    'aturan_pakai' => '3x sehari 5ml',
                    'ingredients' => [
                        [
                            'product_uid' => $paracetamol->uid,
                            'kuantitas' => 1,
                            'harga_satuan' => 15000,
                            'subtotal' => 15000,
                        ],
                    ],
                ],
            ],
        ]);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        $sale = Sale::latest()->first();
        $this->assertNotNull($sale->prescription);
        $this->assertEquals('dr. Hendra', $sale->prescription->doctor_name);

        $this->assertCount(1, $sale->compoundedItems);
        $compoundedItem = $sale->compoundedItems->first();
        $this->assertEquals($sale->prescription->uid, $compoundedItem->prescription_uid);
        $this->assertEquals($sale->prescription->uid, $compoundedItem->prescription->uid);
    }

    public function test_stock_receiving_automatically_allocates_and_groups_batch_by_expired_date(): void
    {
        $this->user->assignRole('admin');

        $supplier = Supplier::create([
            'nama' => 'PT Farmasi Sentosa',
            'store_uid' => $this->store->uid,
        ]);

        $product = Product::create([
            'nama' => 'Amoxicillin 500mg Kapsul',
            'stok' => 0,
            'harga_beli' => 5000,
            'harga_jual' => 8000,
            'status' => 'active',
            'is_jasa' => false,
        ]);

        // 1. Simulate receiving item with expired_date 2027-12-31 and qty 10
        $res1 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'status_pembayaran' => 'pending',
                'metode_transaksi' => 'credit',
                'tanggal_terima' => now()->toDateString(),
                'items' => [
                    [
                        'product_uid' => $product->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 5000,
                        'expired_date' => '2027-12-31',
                    ],
                ],
            ]);

        $res1->assertStatus(201);

        // Assert batch created with current_stock = 10, batch_number generated
        $batches = ProductBatch::withoutGlobalScopes()
            ->where('store_uid', $this->store->uid)
            ->where('product_uid', $product->uid)
            ->get();

        $this->assertCount(1, $batches);
        $batch1 = $batches->first();
        $this->assertEquals(10, (float) $batch1->current_stock);
        $this->assertNotEmpty($batch1->batch_number);
        $this->assertStringStartsWith('BTH-20271231-', $batch1->batch_number);

        // 2. Simulate second receiving item for SAME product with SAME expired_date 2027-12-31 and qty 5
        $res2 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'status_pembayaran' => 'pending',
                'metode_transaksi' => 'credit',
                'tanggal_terima' => now()->toDateString(),
                'items' => [
                    [
                        'product_uid' => $product->uid,
                        'kuantitas' => 5,
                        'harga_beli' => 5000,
                        'expired_date' => '2027-12-31',
                    ],
                ],
            ]);

        $res2->assertStatus(201);

        // Assert only 1 batch exists for this product with current_stock = 15
        $batchesAfterSecond = ProductBatch::withoutGlobalScopes()
            ->where('store_uid', $this->store->uid)
            ->where('product_uid', $product->uid)
            ->get();

        $this->assertCount(1, $batchesAfterSecond);
        $this->assertEquals(15, (float) $batchesAfterSecond->first()->current_stock);

        // 3. Simulate receiving for SAME product with DIFFERENT expired_date 2028-06-30 and qty 8
        $res3 = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'status_pembayaran' => 'pending',
                'metode_transaksi' => 'credit',
                'tanggal_terima' => now()->toDateString(),
                'items' => [
                    [
                        'product_uid' => $product->uid,
                        'kuantitas' => 8,
                        'harga_beli' => 5000,
                        'expired_date' => '2028-06-30',
                    ],
                ],
            ]);

        $res3->assertStatus(201);

        // Assert 2 batches now exist for this product
        $batchesAfterThird = ProductBatch::withoutGlobalScopes()
            ->where('store_uid', $this->store->uid)
            ->where('product_uid', $product->uid)
            ->get();

        $this->assertCount(2, $batchesAfterThird);
    }
}
