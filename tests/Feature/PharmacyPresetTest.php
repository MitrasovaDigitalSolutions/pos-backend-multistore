<?php

namespace Tests\Feature;

use App\Models\AppLicense;
use App\Models\CashAccount;
use App\Models\Prescription;
use App\Models\PrescriptionHistory;
use App\Models\PrescriptionHistoryIngredient;
use App\Models\PrescriptionIngredient;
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
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use App\Models\GeneralLedger;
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
        $this->user->assignRole('admin');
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

    public function test_saving_and_listing_prescription_templates(): void
    {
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

        $createRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/pharmacy/prescriptions', [
                'nama_racikan' => 'Racikan Paracetamol Template',
                'jenis_racikan' => 'puyer',
                'aturan_pakai' => '3x1 bungkus',
                'tuslah_fee' => 3000,
                'embalase_fee' => 1500,
                'ingredients' => [
                    [
                        'product_uid' => $paracetamol->uid,
                        'nama_produk' => 'Paracetamol 500mg',
                        'kuantitas' => 5,
                        'dosis' => '0.5 tablet',
                    ],
                ],
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.nama_racikan', 'Racikan Paracetamol Template');

        $templateUid = $createRes->json('data.uid');

        // Test listing
        $listRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/prescriptions?search=Template');

        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_racikan', 'Racikan Paracetamol Template');

        // Test show
        $showRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/pharmacy/prescriptions/{$templateUid}");

        $showRes->assertStatus(200)
            ->assertJsonPath('data.nama_racikan', 'Racikan Paracetamol Template')
            ->assertJsonCount(1, 'data.ingredients');

        // Test delete
        $delRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/pharmacy/prescriptions/{$templateUid}");

        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('prescriptions', ['uid' => $templateUid]);
    }

    public function test_pharmacy_checkout_with_prescription_racikan_deducts_ingredients_stock_fefo_and_records_history(): void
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

        // Regular checkout item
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
            'prescriptions' => [
                [
                    'nama_racikan' => 'Puyer Flu & Batuk',
                    'jenis_racikan' => 'puyer',
                    'jumlah_kemasan' => 10,
                    'aturan_pakai' => '3x1 bungkus sesudah makan',
                    'tuslah_fee' => 3000,
                    'embalase_fee' => 2000,
                    'total_harga' => 12500,
                    'save_as_template' => true,
                    'ingredients' => [
                        [
                            'product_uid' => $paracetamol->uid,
                            'kuantitas' => 5,
                            'dosis' => '0.5 tablet',
                            'harga_satuan' => 1000,
                            'subtotal' => 5000,
                        ],
                        [
                            'product_uid' => $ctm->uid,
                            'kuantitas' => 5,
                            'dosis' => '0.5 tablet',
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

        // Assert PrescriptionHistory and Ingredients created
        $sale = Sale::latest()->first();
        $this->assertCount(1, $sale->prescriptionHistories);
        $history = $sale->prescriptionHistories->first();
        $this->assertEquals('Puyer Flu & Batuk', $history->nama_racikan);
        $this->assertEquals('puyer', $history->jenis_racikan);
        $this->assertEquals(10, $history->jumlah_kemasan);
        $this->assertEquals(3000, (float) $history->tuslah_fee);
        $this->assertEquals(2000, (float) $history->embalase_fee);
        $this->assertEquals(12500, (float) $history->total_harga);
        $this->assertNotNull($history->prescription_uid);

        $this->assertCount(2, $history->ingredients);

        // Assert Paracetamol batches & stock depleted
        $batchP1->refresh();
        $batchP2->refresh();
        $this->assertEquals(0, (float) $batchP1->current_stock);
        $this->assertEquals('depleted', $batchP1->status);
        $this->assertEquals(15, (float) $batchP2->current_stock);
        $this->assertEquals(15, (float) $paracetamol->storeRecord($this->store->uid)->stok);

        // Assert CTM batch & stock depleted
        $batchC1->refresh();
        $batchC1->refresh();
        $this->assertEquals(0, (float) $batchC1->current_stock);
        $this->assertEquals('depleted', $batchC1->status);
        $this->assertEquals(15, (float) $ctm->storeRecord($this->store->uid)->stok);

        // Verify API endpoint for racikan history
        $historyRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/pharmacy/prescriptions/history?search=Puyer');

        $historyRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama_racikan', 'Puyer Flu & Batuk')
            ->assertJsonCount(2, 'data.0.ingredients');

        // Verify transaction detail endpoint includes prescription_histories & compounded_items
        $trxRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/transactions/{$sale->uid}");

        $trxRes->assertStatus(200)
            ->assertJsonPath('data.prescription_histories.0.nama_racikan', 'Puyer Flu & Batuk')
            ->assertJsonPath('data.compounded_items.0.nama_racikan', 'Puyer Flu & Batuk');
    }

    public function test_pharmacy_checkout_with_compounded_items_alias_payload(): void
    {
        $paracetamol = Product::create([
            'nama' => 'Paracetamol 500mg Strip',
            'harga_jual' => 1000,
            'stok' => 20,
        ]);
        $paracetamol->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_jual' => 1000,
            'stok' => 20,
        ]);

        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $paracetamol->uid,
            'batch_number' => 'BTH-PCT-ALIAS',
            'expired_date' => now()->addYear()->toDateString(),
            'initial_stock' => 20,
            'current_stock' => 20,
            'buy_price' => 500,
            'status' => 'active',
        ]);

        $payload = [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 210000,
            'items' => [
                [
                    'product_uid' => $paracetamol->uid,
                    'quantity' => 1,
                ],
            ],
            'compounded_items' => [
                [
                    'uid' => '83844d64-755a-45f8-8ba1-98c66a7e2423',
                    'nama_racikan' => 'Batuk Berdahak',
                    'jenis_racikan' => 'puyer',
                    'jumlah_kemasan' => 10,
                    'aturan_pakai' => '3 x 1 Sehari Sebelum Makan',
                    'tuslah_fee' => 5000,
                    'embalase_fee' => 2000,
                    'total_harga' => 202000,
                    'notes' => null,
                    'ingredients' => [
                        [
                            'product_uid' => $paracetamol->uid,
                            'nama_produk' => 'Paracetamol 500mg Strip',
                            'kuantitas' => 5,
                            'dosis_per_kemasan' => '0.5 tablet',
                            'harga_satuan' => 1000,
                            'subtotal' => 5000,
                            'stok_tersedia' => 20,
                        ],
                    ],
                ],
            ],
        ];

        $req = Request::create('/api/v1/transactions', 'POST', $payload);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        $sale = Sale::latest()->first();
        $this->assertEquals(203000, $sale->subtotal);
        $this->assertEquals(203000, $sale->total);
        $this->assertCount(1, $sale->prescriptionHistories);
        $history = $sale->prescriptionHistories->first();
        $this->assertEquals('Batuk Berdahak', $history->nama_racikan);
        $this->assertEquals(10, $history->jumlah_kemasan);

        // Verify GET transaction detail returns both prescription_histories and compounded_items
        $trxRes = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/transactions/{$sale->uid}");

        $trxRes->assertStatus(200)
            ->assertJsonPath('data.prescription_histories.0.nama_racikan', 'Batuk Berdahak')
            ->assertJsonPath('data.compounded_items.0.nama_racikan', 'Batuk Berdahak');
    }

    public function test_pharmacy_checkout_posts_balanced_general_ledger_with_racikan_cogs(): void
    {
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);

        $paracetamol = Product::create([
            'nama' => 'Paracetamol 500mg Raw',
            'harga_beli' => 400,
            'harga_jual' => 1000,
            'stok' => 50,
        ]);
        $paracetamol->productStores()->create([
            'store_uid' => $this->store->uid,
            'harga_beli' => 400,
            'harga_jual' => 1000,
            'stok' => 50,
        ]);

        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $paracetamol->uid,
            'batch_number' => 'BTH-PCT-GL',
            'expired_date' => now()->addYear()->toDateString(),
            'initial_stock' => 50,
            'current_stock' => 50,
            'buy_price' => 400,
            'status' => 'active',
        ]);

        $payload = [
            'metode_pembayaran' => 'cash',
            'nominal_bayar' => 50000,
            'prescriptions' => [
                [
                    'nama_racikan' => 'Puyer Demam Anak',
                    'jenis_racikan' => 'puyer',
                    'jumlah_kemasan' => 10,
                    'aturan_pakai' => '3x1 sesudah makan',
                    'tuslah_fee' => 5000,
                    'embalase_fee' => 2000,
                    'total_harga' => 17000, // 10000 (bahan) + 7000 (fee)
                    'ingredients' => [
                        [
                            'product_uid' => $paracetamol->uid,
                            'nama_produk' => 'Paracetamol 500mg Raw',
                            'kuantitas' => 10, // 10 * 400 = 4000 (HPP), 10 * 1000 = 10000 (Jual)
                            'harga_satuan' => 1000,
                            'subtotal' => 10000,
                        ],
                    ],
                ],
            ],
        ];

        $req = Request::create('/api/v1/transactions', 'POST', $payload);
        $req->headers->set('X-Store-UID', $this->store->uid);
        $req->setUserResolver(fn () => $this->user);

        $saleService = app(SaleService::class);
        $res = $saleService->checkout($req);

        $this->assertEquals(201, $res->getStatusCode());

        $sale = Sale::latest()->first();
        $this->assertEquals(17000, $sale->total);

        // Verify GeneralLedger entries
        $glEntries = GeneralLedger::where('reference_type', 'sale')
            ->where('reference_uid', $sale->uid)
            ->get();

        $this->assertNotEmpty($glEntries);

        $totalDebit = (float) $glEntries->sum('debit');
        $totalCredit = (float) $glEntries->sum('credit');

        // Debit must equal Credit (Neraca Balanced)
        $this->assertEquals($totalDebit, $totalCredit);
        $this->assertGreaterThan(0, $totalDebit);

        // Verify Kas received (Debit 17.000)
        $kasLine = $glEntries->first(fn ($entry) => $entry->debit == 17000);
        $this->assertNotNull($kasLine);

        // Verify Pendapatan Penjualan (Credit 17.000)
        $penjualanLine = $glEntries->first(fn ($entry) => $entry->credit == 17000);
        $this->assertNotNull($penjualanLine);

        // Verify HPP racikan ingredients (Debit 4.000 = 10 qty * 400 harga_beli)
        $cogsLine = $glEntries->first(fn ($entry) => $entry->debit == 4000);
        $this->assertNotNull($cogsLine);

        // Verify Persediaan berkurang (Credit 4.000)
        $inventoryLine = $glEntries->first(fn ($entry) => $entry->credit == 4000);
        $this->assertNotNull($inventoryLine);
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

    public function test_show_by_barcode_includes_active_fefo_batches_in_pharmacy_preset(): void
    {
        $product = Product::create([
            'nama' => 'Amoxicillin 500mg',
            'barcode' => 'AMX-500-TEST',
            'harga_jual' => 8000,
            'stok' => 20,
            'status' => 'active',
        ]);

        // Create 2 batches: one expiring 2027-01-22 (qty 5), one expiring 2027-05-10 (qty 10), and one depleted (qty 0)
        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BTH-20270510-0002',
            'expired_date' => '2027-05-10',
            'initial_stock' => 10,
            'current_stock' => 10,
            'status' => 'active',
        ]);

        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BTH-20270122-0001',
            'expired_date' => '2027-01-22',
            'initial_stock' => 5,
            'current_stock' => 5,
            'status' => 'active',
        ]);

        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BTH-DEPLETED-0000',
            'expired_date' => '2026-12-31',
            'initial_stock' => 5,
            'current_stock' => 0,
            'status' => 'depleted',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/products/barcode/{$product->barcode}");

        $response->assertStatus(200);
        $data = $response->json('data');

        $this->assertNotEmpty($data);
        $firstItem = $data[0];
        $this->assertEquals($product->uid, $firstItem['uid']);
        $this->assertArrayHasKey('batches', $firstItem);

        // Only 2 active batches with current_stock > 0 should be present
        $this->assertCount(2, $firstItem['batches']);

        // First batch must be 2027-01-22 (FEFO order)
        $this->assertEquals('2027-01-22', $firstItem['batches'][0]['expired_date']);
        $this->assertEquals('2027-01-22', $firstItem['batches'][0]['tanggal_kedaluarsa']);
        $this->assertEquals(5, $firstItem['batches'][0]['qty_batch']);
        $this->assertNotEmpty($firstItem['batches'][0]['tanggal_terima']);

        // Second batch must be 2027-05-10
        $this->assertEquals('2027-05-10', $firstItem['batches'][1]['expired_date']);
        $this->assertEquals(10, $firstItem['batches'][1]['qty_batch']);
    }

    public function test_product_sync_includes_active_fefo_batches_in_pharmacy_preset(): void
    {
        $product = Product::create([
            'nama' => 'Cefixime 100mg',
            'barcode' => 'CFX-100-TEST',
            'harga_jual' => 15000,
            'stok' => 25,
            'status' => 'active',
        ]);

        ProductBatch::create([
            'store_uid' => $this->store->uid,
            'product_uid' => $product->uid,
            'batch_number' => 'BTH-20270820-0001',
            'expired_date' => '2027-08-20',
            'initial_stock' => 15,
            'current_stock' => 15,
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson('/api/v1/products/sync');

        $response->assertStatus(200);
        $items = $response->json('data.items');
        $this->assertNotEmpty($items);

        $targetProduct = collect($items)->firstWhere('uid', $product->uid);
        $this->assertNotNull($targetProduct);
        $this->assertArrayHasKey('batches', $targetProduct);
        $this->assertCount(1, $targetProduct['batches']);
        $this->assertEquals('BTH-20270820-0001', $targetProduct['batches'][0]['batch_number']);
        $this->assertEquals('2027-08-20', $targetProduct['batches'][0]['tanggal_kedaluarsa']);
        $this->assertEquals(15, $targetProduct['batches'][0]['qty_batch']);
    }
}
