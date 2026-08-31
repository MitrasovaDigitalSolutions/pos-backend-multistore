<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\AppSetting;
use App\Models\ProductStore;
use App\Models\StockReceiving;
use App\Models\Store;
use App\Models\User;
use App\Models\Supplier;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductPricingTest extends TestCase
{
    use RefreshDatabase;

    protected User $managerUser;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 3, 'nama' => 'Kas Bank', 'tipe' => 'bank', 'saldo' => 0]);
        
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID, 'value' => 1]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID, 'value' => 2]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_BANK_UID, 'value' => 3]);

        $this->managerUser = User::create([
            'name' => 'Manager Store',
            'username' => 'manager_store',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->managerUser->assignRole('manajer_toko');

        $this->product = Product::create([
            'nama' => 'Beras Pandan Wangi 5kg',
            'merek' => 'Cianjur',
            'harga_beli' => 10000,
            'harga_jual' => 12000, // 20% margin
        ]);
    }

    public function test_product_creation_ignores_stock_and_defaults_to_zero(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Teh Manis',
                'merek' => 'Sosro',
                'stok' => 999, // Should be ignored
                'harga_jual' => 5000,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.nama', 'Teh Manis')
            ->assertJsonPath('data.stok', 0); // Defaults to 0
    }

    public function test_product_auto_calculates_margin_and_selling_price(): void
    {
        // Case 1: Provided harga_beli and harga_jual -> calculates margin
        $p1 = Product::create([
            'nama' => 'Product A',
            'harga_beli' => 10000,
            'harga_jual' => 12500,
        ]);
        $this->assertEquals(25.00, $p1->margin);

        // Case 2: Provided harga_beli and margin -> calculates harga_jual
        $p2 = Product::create([
            'nama' => 'Product B',
            'harga_beli' => 10000,
            'margin' => 15.00,
        ]);
        $this->assertEquals(11500, $p2->harga_jual);

        // Case 3: Update margin -> updates harga_jual accordingly
        $p1->update(['margin' => 50.00]);
        $this->assertEquals(15000, $p1->fresh()->harga_jual);
    }

    public function test_compare_prices_endpoint(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/compare-prices', [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'harga_beli' => 11000, // Cost increased from 10k to 11k
                    ]
                ]
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Beras Pandan Wangi 5kg')
            ->assertJsonPath('data.0.harga_beli_lama', 10000)
            ->assertJsonPath('data.0.harga_beli_baru', 11000)
            ->assertJsonPath('data.0.harga_jual_lama', 12000)
            ->assertJsonPath('data.0.margin_lama', 20)
            ->assertJsonPath('data.0.harga_jual_saran', 13200) // 11000 * 1.20
            ->assertJsonPath('data.0.selisih_harga_beli', 1000)
            ->assertJsonPath('data.0.perlu_alert', true)
            ->assertJsonPath('data.0.harga_beli_avg', 10500) // (10000 + 11000) / 2
            ->assertJsonPath('data.0.harga_jual_saran_avg', 12600); // 10500 * 1.20
    }

    public function test_receiving_completion_updates_product_prices(): void
    {
        $supplier = Supplier::create(['nama' => 'PT Test Supplier']);

        // Case 1: Update selling price is FALSE (margin compresses)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Test Supplier',
            ]);

        $response->assertStatus(201);
        $rcvId = $response->json('data.uid');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcvId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 11000,
                        'update_harga_jual' => false,
                    ]
                ]
            ])->assertStatus(200);

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcvId}/complete")
            ->assertStatus(200);
        $productFresh = $this->product->fresh();
        $this->assertEquals(11000, $productFresh->harga_beli);
        $this->assertEquals(12000, $productFresh->harga_jual); // Unchanged
        $this->assertEquals(9.09, $productFresh->margin); // Compressed margin: ((12000-11000)/11000)*100

        // Case 2: Update selling price is TRUE with no custom price (uses existing margin)
        // Set product back to 20% margin first
        $this->product->refresh();
        $this->product->update(['margin' => 20.00, 'harga_beli' => 10000, 'harga_jual' => 12000]);

        $response2 = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Test Supplier',
            ]);

        $response2->assertStatus(201);
        $rcvId2 = $response2->json('data.uid');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcvId2}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 11000,
                        'update_harga_jual' => true,
                    ]
                ]
            ])->assertStatus(200);

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcvId2}/complete")
            ->assertStatus(200);
        $productFresh2 = $this->product->fresh();
        $this->assertEquals(11000, $productFresh2->harga_beli);
        $this->assertEquals(13200, $productFresh2->harga_jual); // 11000 * 1.20
        $this->assertEquals(20.00, $productFresh2->margin); // Preserved margin

        // Case 3: Update selling price is TRUE with a custom new selling price
        $response3 = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Test Supplier',
            ]);

        $response3->assertStatus(201);
        $rcvId3 = $response3->json('data.uid');

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcvId3}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 11000,
                        'update_harga_jual' => true,
                        'harga_jual_baru' => 13500,
                    ]
                ]
            ])->assertStatus(200);

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcvId3}/complete")
            ->assertStatus(200);
        $productFresh3 = $this->product->fresh();
        $this->assertEquals(11000, $productFresh3->harga_beli);
        $this->assertEquals(13500, $productFresh3->harga_jual); // Custom selling price
        $this->assertEquals(22.73, $productFresh3->margin); // ((13500-11000)/11000)*100
    }

    /**
     * Regression: multistore receiving with a custom selling price must not set
     * ProductStore.margin to null (column is NOT NULL, ProductStore has no
     * saving hook to recompute it). Mixed batch: one item updates price, one does not.
     */
    public function test_multistore_receiving_with_custom_selling_price_keeps_margin_non_null(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));

        // ResolveStoreContext middleware rejects users without a store assignment when multistore is on
        $this->managerUser->stores()->attach($store->uid);

        $this->product->storeRecordOrCreate($store->uid);
        $productB = Product::create([
            'nama' => 'Gula Pasir 1kg',
            'harga_beli' => 15000,
            'harga_jual' => 18000,
            'margin' => 20.00,
        ]);
        $productB->storeRecordOrCreate($store->uid);

        $supplier = Supplier::create(['nama' => 'PT Test Supplier']);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'supplier' => 'PT Test Supplier',
            ]);

        $response->assertStatus(201);
        $rcvId = $response->json('data.uid');

        // Item A: custom selling price (the trigger for margin=null), Item B: no price update
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$rcvId}/items", [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 10,
                        'harga_beli' => 11000,
                        'update_harga_jual' => true,
                        'harga_jual_baru' => 13500,
                    ],
                    [
                        'product_uid' => $productB->uid,
                        'kuantitas' => 5,
                        'harga_beli' => 15000,
                        'update_harga_jual' => false,
                    ],
                ]
            ])->assertStatus(200);

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$rcvId}/complete")
            ->assertStatus(200);

        $storeRecordA = $this->product->storeRecord($store->uid);
        $this->assertEquals(13500, $storeRecordA->harga_jual);
        $this->assertEquals(22.73, (float) $storeRecordA->margin); // NOT NULL, recomputed
        $this->assertEquals(10, $storeRecordA->stok);

        $storeRecordB = $productB->storeRecord($store->uid);
        $this->assertEquals(18000, $storeRecordB->harga_jual); // unchanged
        $this->assertEquals(20.00, (float) $storeRecordB->margin);
        $this->assertEquals(5, $storeRecordB->stok);

        // ProductStore rows must never hold a null margin
        $this->assertSame(0, ProductStore::where('store_uid', $store->uid)->whereNull('margin')->count());

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    /**
     * Regression: PUT /products/{uid} is master-only. Payload with fields not
     * in the update rules (e.g. stok) must NOT silently return 200 "success"
     * without persisting anything.
     */
    public function test_put_product_with_only_unknown_field_returns_422(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'stok' => 999, // not an updatable master field
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Tidak ada perubahan yang disimpan. Field tidak dikenali atau nilainya sama.');

        $this->assertSame(0, (int) $this->product->fresh()->stok);
    }

    /**
     * Regression: PUT /products/{uid} with identical values must not report
     * a false success — it is a no-op and should be surfaced as 422.
     */
    public function test_put_product_with_unchanged_values_returns_422(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'nama' => $this->product->nama,
                'harga_jual' => $this->product->harga_jual,
                'harga_beli' => $this->product->harga_beli,
            ])
            ->assertStatus(422);
    }

        /**
     * Regression: Rule::unique('products','nama')->where('status','!=','archived')
     * — unique rule drops the 3rd arg (archived), so the operator becomes the
     * value. Renaming a product to a name held only by an ARCHIVED product
     * must pass validation (archived names are reusable).
     */
    public function test_rename_product_to_archived_product_name_is_allowed(): void
    {
        $archived = Product::create([
            'nama' => 'Air Mineral 600ml',
            'merek' => 'Umum',
            'harga_beli' => 3000,
            'harga_jual' => 4000,
            'status' => 'archived',
            'archived_at' => now(),
            'barcode' => null,
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'nama' => 'Air Mineral 600ml',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.nama', 'Air Mineral 600ml');

        $this->assertSame('Air Mineral 600ml', $this->product->fresh()->nama);
    }

    /**
     * Two ACTIVE products with the same name must still be rejected.
     */
    public function test_duplicate_active_product_name_is_rejected(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Beras Pandan Wangi 5kg', // same as $this->product
                'harga_beli' => 10000,
                'harga_jual' => 12000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('nama');
    }

    /**
     * Regression: PUT /products/{uid} updates master only. In multistore mode
     * the product_stores pivot (per-store price) must NOT be touched.
     */
    public function test_put_product_is_master_only_and_does_not_touch_pivot(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->managerUser->stores()->attach($store->uid);

        $pivot = $this->product->storeRecordOrCreate($store->uid);
        $pivotBefore = [
            'harga_jual' => $pivot->harga_jual,
            'harga_beli' => $pivot->harga_beli,
            'margin' => $pivot->margin,
        ];

        $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'nama' => 'Beras Pandan Wangi 10kg',
                'harga_jual' => 15000,
                'harga_beli' => 12500,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.nama', 'Beras Pandan Wangi 10kg')
            ->assertJsonPath('data.harga_jual', 15000);

        // Master updated
        $fresh = $this->product->fresh();
        $this->assertEquals('Beras Pandan Wangi 10kg', $fresh->nama);
        $this->assertEquals(15000, $fresh->harga_jual);
        $this->assertEquals(12500, $fresh->harga_beli);

        // Pivot untouched (per-store price stays independent)
        $pivotAfter = $this->product->storeRecord($store->uid);
        $this->assertEquals($pivotBefore['harga_jual'], $pivotAfter->harga_jual);
        $this->assertEquals($pivotBefore['harga_beli'], $pivotAfter->harga_beli);
        $this->assertEquals($pivotBefore['margin'], $pivotAfter->margin);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    /**
     * Regression: DELETE /products/{uid} must ALWAYS archive, never hard-delete,
     * even for products with no transaction history. The row stays in the
     * table with status=archived so the name/barcode can be reused.
     */
    public function test_delete_product_always_archives(): void
    {
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/products/{$this->product->uid}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'archived');

        $fresh = $this->product->fresh();
        $this->assertNotNull($fresh, 'product row must still exist');
        $this->assertSame('archived', $fresh->status);
        $this->assertNotNull($fresh->archived_at);
        $this->assertSame($this->product->barcode, $fresh->archived_barcode);
        $this->assertNull($fresh->barcode);
    }

    /**
     * Regression: deleting a product must archive its product_stores pivot
     * rows too (status=archived), not leave them orphaned or active.
     */
    public function test_delete_product_archives_pivot_rows(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->managerUser->stores()->attach($store->uid);

        $pivot = $this->product->storeRecordOrCreate($store->uid);
        $this->assertSame('active', $pivot->status);

        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/products/{$this->product->uid}")
            ->assertStatus(200);

        $pivotAfter = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $this->product->uid)
            ->where('store_uid', $store->uid)
            ->first();
        $this->assertNotNull($pivotAfter, 'pivot row must still exist');
        $this->assertSame('archived', $pivotAfter->status);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    /**
     * Regression: deleting a product referenced by a stock transfer item must
     * archive it (previously the FK RESTRICT on stock_transfer_items made the
     * hard delete blow up with a constraint error).
     */
    public function test_delete_product_with_stock_transfer_archives(): void
    {
        $src = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Sumber', 'is_active' => true]);
        $dst = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Tujuan', 'is_active' => true]);
        $transfer = \App\Models\StockTransfer::create([
            'uid' => (string) Str::uuid(),
            'nomor_transfer' => 'TRF-' . Str::upper(Str::random(6)),
            'store_uid_source' => $src->uid,
            'store_uid_destination' => $dst->uid,
            'status' => 'draft',
        ]);
        \App\Models\StockTransferItem::create([
            'uid' => (string) Str::uuid(),
            'stock_transfer_uid' => $transfer->uid,
            'product_uid' => $this->product->uid,
            'kuantitas' => 1,
        ]);

        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/products/{$this->product->uid}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'archived');

        $this->assertSame('archived', $this->product->fresh()->status);
    }

    private function setBranchCreateProductSetting(string $value): void
    {
        AppSetting::withoutGlobalScope('store')->updateOrCreate(
            ['key' => AppSetting::BRANCH_CAN_CREATE_PRODUCT, 'store_uid' => null],
            ['value' => $value]
        );
    }

    private function setStoreContext(Store $store): void
    {
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->managerUser->stores()->attach($store->uid);
    }

    public function test_branch_store_cannot_create_product_when_setting_false(): void
    {
        $branch = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Cabang', 'is_active' => true]);
        $this->setStoreContext($branch);
        $this->setBranchCreateProductSetting('false');

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Produk Cabang',
                'harga_jual' => 5000,
            ])
            ->assertStatus(403);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_branch_store_can_create_product_when_setting_true(): void
    {
        $branch = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Cabang', 'is_active' => true]);
        $this->setStoreContext($branch);
        $this->setBranchCreateProductSetting('true');

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Produk Cabang Boleh',
                'harga_jual' => 5000,
            ])
            ->assertStatus(201);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_central_store_can_create_product_even_when_setting_false(): void
    {
        $central = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true, 'is_central' => true]);
        $this->setStoreContext($central);
        $this->setBranchCreateProductSetting('false');

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Produk Pusat',
                'harga_jual' => 5000,
            ])
            ->assertStatus(201);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_is_grosir_false_disables_wholesale_discount(): void
    {
        $this->product->update([
            'harga_jual' => 10000,
            'harga_grosir' => 8000,
            'min_qty_grosir' => 5,
            'is_grosir' => false,
            'stok' => 100
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 100000,
                'items' => [
                    ['product_uid' => $this->product->uid, 'quantity' => 10], // 100000
                ],
            ]);

        $response->assertCreated();
        $this->assertEquals(100000, $response->json('data.subtotal'));
        $this->assertEquals(0, $response->json('data.diskon_grosir'));
    }

    public function test_is_grosir_true_applies_wholesale_discount(): void
    {
        $this->product->update([
            'harga_jual' => 10000,
            'harga_grosir' => 8000,
            'min_qty_grosir' => 5,
            'is_grosir' => true,
            'stok' => 100
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 80000,
                'items' => [
                    ['product_uid' => $this->product->uid, 'quantity' => 10], // 80000
                ],
            ]);

        $response->assertCreated();
        $this->assertEquals(100000, $response->json('data.subtotal')); // (10000 * 10) base subtotal per item
        $this->assertEquals(20000, $response->json('data.diskon_grosir')); // (10000 * 10) - 80000
    }

    public function test_product_index_flattens_wholesale_fields_from_pivot(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko 1', 'is_active' => true]);
        $this->setStoreContext($store);

        $this->product->storeRecordOrCreate($store->uid)->update([
            'is_grosir' => true,
            'harga_grosir' => 3500,
            'min_qty_grosir' => 10,
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/products');

        $response->assertOk();

        $item = collect($response->json('data'))
            ->firstWhere('uid', $this->product->uid);
        $this->assertNotNull($item);
        $this->assertTrue($item['is_grosir']);
        $this->assertEquals(3500, $item['harga_grosir']);
        $this->assertEquals(10, $item['min_qty_grosir']);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_unarchive_restores_product_and_pivot_status(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko 1', 'is_active' => true]);
        $this->setStoreContext($store);
        $this->product->storeRecordOrCreate($store->uid);

        $barcode = $this->product->barcode;

        // Archive product
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson('/api/v1/products/' . $this->product->uid)
            ->assertOk();

        $this->assertSame('archived', $this->product->fresh()->status);
        $this->assertNull($this->product->fresh()->barcode);
        $this->assertSame($barcode, $this->product->fresh()->archived_barcode);

        // Unarchive product
        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/products/' . $this->product->uid . '/unarchive')
            ->assertOk();

        $fresh = $this->product->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame($barcode, $fresh->barcode);
        $this->assertNull($fresh->archived_barcode);

        $pivot = ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $this->product->uid)
            ->where('store_uid', $store->uid)
            ->first();
        $this->assertSame('active', $pivot->status);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }
}
