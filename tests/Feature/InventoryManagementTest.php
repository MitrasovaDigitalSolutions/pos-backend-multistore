<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockReceiving;
use App\Models\User;
use App\Models\Supplier;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InventoryManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $managerUser;
    protected User $supervisorUser;
    protected User $cashierUser;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        // Seed roles and permissions
        $this->seed(RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);

        // Create Users
        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->managerUser = User::create([
            'name' => 'Manager Store',
            'username' => 'manager_store',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->managerUser->assignRole('manajer_toko');

        $this->supervisorUser = User::create([
            'name' => 'Supervisor POS',
            'username' => 'spv_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->cashierUser = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');

        // Create a test product
        $this->product = Product::create([
            'nama' => 'Beras Pandan Wangi 5kg',
            'merek' => 'Cianjur',
            'barcode' => '89912345678',
            'stok' => 10,
            'harga' => 75000,
        ]);
    }

    protected function tearDown(): void
    {
        StockMovement::flushEventListeners();
        parent::tearDown();
    }


    public function test_supervisor_and_above_can_view_stock_movements(): void
    {
        // Add a dummy movement
        StockMovement::create([
            'product_uid' => $this->product->uid,
            'tipe' => 'adjustment',
            'kuantitas' => 5,
            'stok_sebelum' => 10,
            'stok_sesudah' => 15,
            'user_uid' => $this->adminUser->uid,
        ]);

        // Supervisor can view movements
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/inventory/movements');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'product_uid', 'tipe', 'kuantitas', 'stok_sebelum', 'stok_sesudah']
                ]
            ]);

        // Cashier CANNOT view movements
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/inventory/movements')
            ->assertStatus(403);
    }

    public function test_manager_and_above_can_create_stock_receiving(): void
    {
        $supplier = Supplier::create([
            'nama' => 'PT Distribusi Sembako',
            'email' => 'sembako@distribusi.com',
            'nomor_telepon' => '0812345678',
            'alamat' => 'Jakarta Barat',
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Distribusi Sembako',
                'nomor_faktur' => 'FAK-12345',
                'catatan' => 'Penerimaan rutin bulanan',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.supplier', 'PT Distribusi Sembako');

        $rcvId = $response->json('data.uid');

        // Add items separately
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcvId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 20,
                        'harga_beli' => 50000,
                    ]
                ]
            ])->assertStatus(200);

        // Complete the receiving note
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcvId}/complete")
            ->assertStatus(200);

        // Verify stock is increased
        $this->assertEquals(30, $this->product->fresh()->stok);

        // Verify stock movement log is created
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product->uid,
            'tipe' => 'receive',
            'kuantitas' => 20,
            'stok_sebelum' => 10,
            'stok_sesudah' => 30,
            'user_uid' => $this->managerUser->uid,
        ]);

        // Supervisor CANNOT create receiving (403)
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Distribusi Sembako',
            ])
            ->assertStatus(403);
    }

    public function test_supervisor_can_view_receiving_and_opname_but_cannot_modify(): void
    {
        $supplier = Supplier::create([
            'nama' => 'PT Test Supplier',
        ]);

        // 1. Create a receiving draft as manager
        $receiving = StockReceiving::create([
            'nomor_penerimaan' => 'RCV-001',
            'supplier_uid' => $supplier->uid,
            'supplier' => 'PT Test Supplier',
            'nomor_faktur' => 'INV-001',
            'status' => 'draft',
            'user_uid' => $this->managerUser->uid,
        ]);

        // 2. Create an opname draft as manager
        $opname = StockOpname::create([
            'nomor_opname' => 'OPN-001',
            'status' => 'draft',
            'user_uid' => $this->managerUser->uid,
        ]);

        // 3. Supervisor can view list of receiving
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/purchase/receiving');
        $response->assertStatus(200)
            ->assertJsonFragment(['nomor_faktur' => 'INV-001']);

        // 4. Supervisor can view detail of receiving
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/purchase/receiving/{$receiving->uid}");
        $response->assertStatus(200);

        // 5. Supervisor can view list of opname
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/inventory/opname');
        $response->assertStatus(200)
            ->assertJsonFragment(['nomor_opname' => 'OPN-001']);

        // 6. Supervisor can view detail of opname
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}");
        $response->assertStatus(200);

        // 7. Supervisor CANNOT update receiving
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$receiving->uid}", [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Changed'
            ])
            ->assertStatus(403);

        // 8. Supervisor CANNOT update opname
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opname->uid}", [
                'status' => 'completed'
            ])
            ->assertStatus(403);
    }

    public function test_manager_and_above_can_create_stock_adjustment(): void
    {
        // Negative adjustment (losses / damage)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $this->product->uid,
                'kuantitas' => -3,
                'alasan' => 'Beras tumpah dan basah',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.kuantitas', -3)
            ->assertJsonPath('data.stok_sebelum', 10)
            ->assertJsonPath('data.stok_sesudah', 7);

        $this->assertEquals(7, $this->product->fresh()->stok);

        // Verify stock movement log is created
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product->uid,
            'tipe' => 'adjustment',
            'kuantitas' => -3,
            'stok_sebelum' => 10,
            'stok_sesudah' => 7,
            'alasan' => 'Beras tumpah dan basah',
            'user_uid' => $this->managerUser->uid,
        ]);
    }

    public function test_stock_opname_workflow_draft_and_completion(): void
    {
        // 1. Create a draft stock opname (without items first)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname akhir bulan',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.catatan', 'Opname akhir bulan');

        $opnameId = $response->json('data.uid');

        // 2. Update metadata (catatan)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}", [
                'catatan' => 'Opname akhir bulan - Revisi Catatan',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.catatan', 'Opname akhir bulan - Revisi Catatan');

        // Confirm stock is NOT modified in draft state
        $this->assertEquals(10, $this->product->fresh()->stok);
        $this->assertDatabaseMissing('stock_movements', ['tipe' => 'opname']);

        $newBrand = \App\Models\Brand::create(['nama' => 'Brand Baru']);
        $newCategory = \App\Models\Category::create(['nama' => 'Kategori Baru']);

        // 3. Update items via the dedicated items endpoint (including brand and category update)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'brand_uid' => $newBrand->uid,
                        'category_uid' => $newCategory->uid,
                        'stok_fisik' => 12, // Physical has 12 items (discrepancy of +2)
                        'alasan' => 'Selisih temuan di rak',
                    ]
                ]
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.items.0.stok_fisik', 12)
            ->assertJsonPath('data.items.0.brand_uid', $newBrand->uid)
            ->assertJsonPath('data.items.0.category_uid', $newCategory->uid);

        // 4. Finalize the stock opname (returns 202 as it's processed in background)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/finalize");

        $response->assertStatus(202)
            ->assertJsonPath('status', 'success');
        $this->assertContains($response->json('data.status'), ['processing', 'completed']);

        // 5. Verify progress polling returns completed status (sync queue completed it during the request)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/progress");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.progress', 100)
            ->assertJsonPath('data.total_items', 1)
            ->assertJsonPath('data.processed_items', 1);

        // Confirm stock IS updated to physical stock (12), along with brand and category
        $freshProduct = $this->product->fresh();
        $this->assertEquals(12, $freshProduct->stok);
        $this->assertEquals($newBrand->uid, $freshProduct->brand_uid);
        $this->assertEquals($newCategory->uid, $freshProduct->category_uid);

        // Verify stock movement log is created for the discrepancy (+2)
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product->uid,
            'tipe' => 'opname',
            'kuantitas' => 2,
            'stok_sebelum' => 10,
            'stok_sesudah' => 12,
            'referensi_uid' => $opnameId,
            'referensi_tipe' => 'opname',
            'user_uid' => $this->managerUser->uid,
        ]);
    }

    public function test_stock_opname_server_driven_scan_filter_and_item_mutations(): void
    {
        // 1. Create a draft stock opname
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname Direct Scan Test',
            ]);
        $response->assertStatus(201);
        $opnameId = $response->json('data.uid');

        // Create secondary product
        $prod2 = \App\Models\Product::create([
            'nama' => 'Minyak Goreng 2L',
            'merek' => 'Sania',
            'barcode' => '89999990001',
            'stok' => 20,
            'harga' => 35000,
            'is_jasa' => 0,
        ]);
        if (\App\Support\StoreContext::enabled() && \App\Support\StoreContext::uid()) {
            \App\Models\ProductStore::create([
                'store_uid' => \App\Support\StoreContext::uid(),
                'product_uid' => $prod2->uid,
                'stok' => 20,
            ]);
        }

        // 2. Direct Scan product 1 (barcode from this->product) -> should create with stok_fisik=1
        $scanRes1 = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/scan", [
                'barcode' => $this->product->barcode,
            ]);
        $scanRes1->assertStatus(200)
            ->assertJsonPath('data.product_uid', $this->product->uid)
            ->assertJsonPath('data.stok_fisik', 1);

        $item1Uid = $scanRes1->json('data.uid');

        // 3. Scan product 1 again -> should increment stok_fisik to 2
        $scanRes2 = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/scan", [
                'barcode' => $this->product->barcode,
            ]);
        $scanRes2->assertStatus(200)
            ->assertJsonPath('data.stok_fisik', 2)
            ->assertJsonPath('data.selisih', -8); // 2 - 10 = -8

        // 4. Scan product 2 with explicit quantity 25
        $scanRes3 = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/scan", [
                'barcode' => $prod2->barcode,
                'stok_fisik' => 25,
            ]);
        $scanRes3->assertStatus(200)
            ->assertJsonPath('data.stok_fisik', 25)
            ->assertJsonPath('data.selisih', 5); // 25 - 20 = 5

        $item2Uid = $scanRes3->json('data.uid');

        // 5. Query showItems with summary and filters
        $itemsRes = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/items");
        $itemsRes->assertStatus(200)
            ->assertJsonPath('summary.total_count', 2)
            ->assertJsonPath('summary.positive_count', 1)
            ->assertJsonPath('summary.negative_count', 1)
            ->assertJsonPath('summary.match_count', 0);

        // Filter: only positive discrepancy (selisih > 0)
        $diffPlusRes = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/items?filter_selisih=plus");
        $diffPlusRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_uid', $prod2->uid);

        // Search: 'Minyak'
        $searchRes = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/items?search=Minyak");
        $searchRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama', 'Minyak Goreng 2L');

        // 6. Update single item row
        $patchRes = $this->actingAs($this->managerUser, 'sanctum')
            ->patchJson("/api/v1/inventory/opname/{$opnameId}/items/{$item1Uid}", [
                'stok_fisik' => 10,
                'alasan' => 'Sudah dicek ulang rak belakang',
            ]);
        $patchRes->assertStatus(200)
            ->assertJsonPath('data.stok_fisik', 10)
            ->assertJsonPath('data.selisih', 0)
            ->assertJsonPath('data.alasan', 'Sudah dicek ulang rak belakang');

        // Verify summary updated
        $itemsResUpdated = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/items");
        $itemsResUpdated->assertStatus(200)
            ->assertJsonPath('summary.match_count', 1)
            ->assertJsonPath('summary.negative_count', 0);

        // 7. Delete single item row
        $delItemRes = $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/inventory/opname/{$opnameId}/items/{$item1Uid}");
        $delItemRes->assertStatus(200);

        $this->assertDatabaseMissing('stock_opname_items', ['uid' => $item1Uid]);

        // 8. Clear all items
        $clearRes = $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/inventory/opname/{$opnameId}/items");
        $clearRes->assertStatus(200);

        $this->assertDatabaseMissing('stock_opname_items', ['stock_opname_uid' => $opnameId]);
    }

    public function test_stock_opname_cannot_be_modified_or_deleted_after_finalization(): void
    {
        // 1. Create a draft stock opname
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname Akhir Tahun',
            ]);

        $opnameId = $response->json('data.uid');

        // Add items
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'stok_fisik' => 15,
                        'alasan' => 'Opname Tahunan',
                    ]
                ]
            ])->assertOk();

        // Finalize
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/finalize")
            ->assertStatus(202);

        // Try to update metadata -> should return 422
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}", [
                'catatan' => 'Opname Akhir Tahun - Update',
            ])->assertStatus(422);

        // Try to update items -> should return 422
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'stok_fisik' => 18,
                    ]
                ]
            ])->assertStatus(422);

        // Try to delete -> should return 422
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/inventory/opname/{$opnameId}")
            ->assertStatus(422);

        // Try to finalize again -> should return 422
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/finalize")
            ->assertStatus(422);
    }

    public function test_stock_opname_finalize_rollback_on_failure(): void
    {
        // Register an event listener to trigger failure on StockMovement save
        StockMovement::saving(function ($movement) {
            if ($movement->alasan === 'trigger_failure') {
                throw new \Exception('Simulated Database Crash');
            }
        });

        // 1. Create a draft stock opname
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname Test Rollback',
            ]);

        $opnameId = $response->json('data.uid');

        // Add 2 items: 1st valid, 2nd will trigger failure
        $product2 = Product::create([
            'nama' => 'Minyak Goreng 2L',
            'stok' => 5,
            'harga' => 30000,
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'stok_fisik' => 15,
                        'alasan' => 'Valid movement',
                    ],
                    [
                        'product_uid' => $product2->uid,
                        'stok_fisik' => 8,
                        'alasan' => 'trigger_failure',
                    ]
                ]
            ])->assertOk();

        // Finalize (sync queue will run it and hit the exception)
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/{$opnameId}/finalize")
            ->assertStatus(202);

        // Confirm that BOTH product stocks are NOT modified due to transaction rollback
        $this->assertEquals(10, $this->product->fresh()->stok);
        $this->assertEquals(5, $product2->fresh()->stok);

        // Verify that stock movements were NOT saved to DB
        $this->assertDatabaseMissing('stock_movements', ['alasan' => 'Valid movement']);
        $this->assertDatabaseMissing('stock_movements', ['alasan' => 'trigger_failure']);

        // Check progress polling - should show status 'failed' and contain error message
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opnameId}/progress");

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.progress', 0);

        $this->assertStringContainsString('Simulated Database Crash', $response->json('data.error_message'));
    }

    public function test_sales_checkout_records_sale_stock_movement(): void
    {
        // Create and complete a transaction as cashier in one go
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 200000,
                'items' => [
                    ['product_uid' => $this->product->uid, 'quantity' => 2],
                ],
            ]);

        $response->assertCreated();
        $trxId = $response->json('data.uid');

        // Stock decreased from 10 to 8
        $this->assertEquals(8, $this->product->fresh()->stok);

        // Verify stock movement of type 'sale' with kuantitas = -2
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product->uid,
            'tipe' => 'sale',
            'kuantitas' => -2,
            'stok_sebelum' => 10,
            'stok_sesudah' => 8,
            'referensi_uid' => $trxId,
            'referensi_tipe' => 'sale',
        ]);
    }

    public function test_stock_opname_show_and_items_pagination(): void
    {
        // 1. Create a draft stock opname
        $opname = StockOpname::create([
            'nomor_opname' => 'OPN-TEST-PAGINATE',
            'status' => 'draft',
            'user_uid' => $this->managerUser->uid,
        ]);

        // Create 3 products
        $p1 = Product::create(['nama' => 'Product 1', 'stok' => 5, 'harga' => 1000]);
        $p2 = Product::create(['nama' => 'Product 2', 'stok' => 10, 'harga' => 2000]);
        $p3 = Product::create(['nama' => 'Product 3', 'stok' => 15, 'harga' => 3000]);

        // Add them to opname items
        $opname->items()->create(['product_uid' => $p1->uid, 'stok_sistem' => 5, 'stok_fisik' => 5, 'selisih' => 0]);
        $opname->items()->create(['product_uid' => $p2->uid, 'stok_sistem' => 10, 'stok_fisik' => 10, 'selisih' => 0]);
        $opname->items()->create(['product_uid' => $p3->uid, 'stok_sistem' => 15, 'stok_fisik' => 15, 'selisih' => 0]);

        // 2. Call show endpoint (GET /opname/{id})
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}");

        $response->assertStatus(200)
            ->assertJsonPath('data.items_count', 3);
        
        // Assert that the items relation is NOT present in the data to ensure header separation
        $this->assertNull($response->json('data.items'));

        // 3. Call items endpoint (GET /opname/{id}/items) with pagination per_page = 2
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}/items?per_page=2");

        $response->assertStatus(200)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.nama', 'Product 1')
            ->assertJsonPath('data.1.nama', 'Product 2');

        // Test sorting explicit DESC
        $descResponse = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}/items?sort_by=nama&sort_order=desc");
        $descResponse->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Product 3')
            ->assertJsonPath('data.1.nama', 'Product 2')
            ->assertJsonPath('data.2.nama', 'Product 1');

        // 4. Call items endpoint for Page 2
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}/items?per_page=2&page=2");

        $response->assertStatus(200)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(1, 'data'); // Page 2 has 1 item

        // 5. Call all items endpoint (GET /opname/{id}/items/all) without pagination
        $responseAll = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/inventory/opname/{$opname->uid}/items/all");

        $responseAll->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Seluruh data item opname berhasil dimuat')
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    '*' => [
                        'uid',
                        'product_uid',
                        'nama',
                        'barcode',
                        'stok_sistem',
                        'stok_fisik',
                        'selisih',
                        'alasan',
                        'category_uid',
                        'category_name',
                        'brand_uid',
                        'brand_name',
                    ],
                ],
            ]);
    }

    // H3: stock adjustment must not drive stock negative.
    public function test_stock_adjustment_cannot_make_stock_negative(): void
    {
        // product starts with stok = 10
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $this->product->uid,
                'kuantitas' => -50,
                'alasan' => 'Penyesuaian berlebih',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['kuantitas']);

        // Stock unchanged, no movement logged.
        $this->assertEquals(10, $this->product->fresh()->stok);
        $this->assertDatabaseMissing('stock_movements', [
            'product_uid' => $this->product->uid,
            'kuantitas' => -50,
        ]);
    }

    public function test_stock_adjustment_to_exactly_zero_is_allowed(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $this->product->uid,
                'kuantitas' => -10, // 10 -> 0
                'alasan' => 'Habis terpakai',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.stok_sesudah', 0);

        $this->assertEquals(0, $this->product->fresh()->stok);
    }

    // H4: completing a receiving twice must not add stock twice.
    public function test_completing_receiving_twice_does_not_double_stock(): void
    {
        $supplier = Supplier::create(['nama' => 'PT Distribusi Sembako']);

        $rcv = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Distribusi Sembako',
                'nomor_faktur' => 'FAK-DUP-1',
            ])->json('data.uid');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcv}/items", [
                'items' => [
                    ['product_uid' => $this->product->uid, 'kuantitas' => 20, 'harga_beli' => 50000],
                ],
            ])->assertStatus(200);

        // First completion succeeds: 10 + 20 = 30
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcv}/complete")
            ->assertStatus(200);

        $this->assertEquals(30, $this->product->fresh()->stok);

        // Second completion must be rejected, stock stays at 30.
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcv}/complete")
            ->assertStatus(422);

        $this->assertEquals(30, $this->product->fresh()->stok);
    }

    private function makeOpnameSheet(array $rows, array $header = ['NO', 'KATEGORI', 'BARCODE', 'NAMA PRODUK', 'SISTEM', 'FISIK'])
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([$header], null, 'A1');
        if (!empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $path = tempnam(sys_get_temp_dir(), 'opname') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

        return \Illuminate\Http\UploadedFile::fake()->createWithContent('opname.xlsx', file_get_contents($path));
    }

    public function test_import_xlsx_creates_draft_stock_opname_with_partial_skip(): void
    {
        $product = Product::create([
            'nama' => 'Gula Pasir 1kg',
            'barcode' => '8991002101234',
            'stok' => 10,
            'harga' => 15000,
        ]);

        $file = $this->makeOpnameSheet([
            [1, 'Sembako', '8991002101234', 'Gula Pasir 1kg', 10, 12],   // valid, selisih +2
            [2, 'Lainnya', '0000000000000', 'Produk Tak Dikenal', 5, 5], // barcode unknown -> skip
            [3, 'Sembako', '', 'Tanpa Barcode', 1, 1],                   // tanpa barcode -> ignore
            [4, 'Sembako', '8991002101234', 'Duplikat', 10, 9],          // duplikat -> skip
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname/import', ['file' => $file]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.total_imported', 1)
            ->assertJsonPath('data.total_skipped', 2);

        $skippedBarcodes = array_column($response->json('data.skipped'), 'barcode');
        $this->assertEquals(['8991002101234', '0000000000000'], $skippedBarcodes);

        $opnameId = $response->json('data.uid');
        $this->assertDatabaseHas('stock_opname_items', [
            'stock_opname_uid' => $opnameId,
            'product_uid' => $product->uid,
            'stok_sistem' => 10,
            'stok_fisik' => 12,
            'selisih' => 2,
        ]);

        // Draft belum mengubah stok produk.
        $this->assertEquals(10, $product->fresh()->stok);
    }

    public function test_import_xlsx_rejects_changed_format(): void
    {
        Product::create(['nama' => 'Gula Pasir 1kg', 'barcode' => '8991002101234', 'stok' => 10, 'harga' => 15000]);

        // Header diubah: kolom BARCODE diganti KODE.
        $file = $this->makeOpnameSheet(
            [[1, 'Sembako', '8991002101234', 'Gula Pasir 1kg', 10, 12]],
            ['NO', 'KATEGORI', 'KODE', 'NAMA PRODUK', 'SISTEM', 'FISIK']
        );

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname/import', ['file' => $file]);

        $response->assertStatus(422)
            ->assertJsonPath('expected.2', 'BARCODE')
            ->assertJsonPath('found.2', 'KODE');

        $this->assertDatabaseMissing('stock_opnames', ['status' => 'draft']);
    }

    public function test_import_xlsx_into_existing_draft_replaces_items(): void
    {
        $product = Product::create([
            'nama' => 'Gula Pasir 1kg',
            'barcode' => '8991002101234',
            'stok' => 10,
            'harga' => 15000,
        ]);

        // Buat draft dengan 1 item lama (Beras Pandan Wangi, stok_fisik 12)
        $opnameId = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', ['catatan' => 'Opname Import'])
            ->json('data.uid');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$opnameId}/items", [
                'items' => [
                    ['product_uid' => $this->product->uid, 'stok_fisik' => 12],
                ],
            ])->assertOk();

        // Import file berisi produk gula -> item lama harus tergantikan
        $file = $this->makeOpnameSheet([
            [1, 'Sembako', '8991002101234', 'Gula Pasir 1kg', 10, 7],
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/import/{$opnameId}", ['file' => $file]);

        $response->assertStatus(200)
            ->assertJsonPath('data.uid', $opnameId)
            ->assertJsonPath('data.total_imported', 1);

        $this->assertDatabaseMissing('stock_opname_items', [
            'stock_opname_uid' => $opnameId,
            'product_uid' => $this->product->uid,
        ]);
        $this->assertDatabaseHas('stock_opname_items', [
            'stock_opname_uid' => $opnameId,
            'product_uid' => $product->uid,
            'stok_sistem' => 10,
            'stok_fisik' => 7,
            'selisih' => -3,
        ]);

        // Draft belum mengubah stok produk
        $this->assertEquals(10, $product->fresh()->stok);
    }

    public function test_import_xlsx_rejects_non_draft_opname(): void
    {
        $opname = StockOpname::create([
            'nomor_opname' => 'OPN-FINALIZED',
            'status' => 'completed',
            'user_uid' => $this->managerUser->uid,
        ]);

        $file = $this->makeOpnameSheet([
            [1, 'Sembako', '8991002101234', 'Gula Pasir 1kg', 10, 7],
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/inventory/opname/import/{$opname->uid}", ['file' => $file])
            ->assertStatus(422);
    }

    public function test_download_opname_sheet_pdf_and_xlsx(): void
    {
        $xlsxResponse = $this->actingAs($this->supervisorUser, 'sanctum')
            ->get('/api/v1/inventory/opname/sheet/xlsx');

        $xlsxResponse->assertStatus(200);
        $this->assertStringContainsString(
            'spreadsheetml',
            $xlsxResponse->headers->get('content-type') ?? ''
        );

        $pdfResponse = $this->actingAs($this->supervisorUser, 'sanctum')
            ->get('/api/v1/inventory/opname/sheet/pdf');

        $pdfResponse->assertStatus(200);
        $this->assertStringContainsString('pdf', $pdfResponse->headers->get('content-type') ?? '');
    }
}
