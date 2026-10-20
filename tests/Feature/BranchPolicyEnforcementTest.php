<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockOpname;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\StoreSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BranchPolicyEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Store $centralStore;
    protected Store $branchStoreA;
    protected Store $branchStoreB;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolePermissionSeeder::class,
            ChartOfAccountSeeder::class,
            TransactionCoaMappingSeeder::class,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_branch_policy',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->centralStore = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Gudang Pusat',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchStoreA = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Cabang Barat',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->branchStoreB = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Cabang Timur',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->admin->stores()->attach([
            $this->centralStore->uid,
            $this->branchStoreA->uid,
            $this->branchStoreB->uid,
        ]);

        config(['multistore.enabled' => true]);
        (new StoreSeeder())->seed($this->centralStore);
        (new StoreSeeder())->seed($this->branchStoreA);
        (new StoreSeeder())->seed($this->branchStoreB);

        $this->product = Product::create([
            'nama' => 'Produk Uji Kebijakan',
            'harga_beli' => 10000,
            'harga_jual' => 20000,
            'is_jasa' => false,
            'status' => 'active',
        ]);
    }

    private function setPolicy(string $key, string $value): void
    {
        AppSetting::withoutGlobalScope('store')->updateOrCreate(
            ['key' => $key, 'store_uid' => null],
            [
                'uid' => (string) Str::uuid(),
                'value' => $value,
                'label' => $key,
                'group_name' => 'branch_policy',
                'value_type' => 'boolean',
            ]
        );
    }

    public function test_branch_can_create_product_policy(): void
    {
        $this->setPolicy(AppSetting::BRANCH_CAN_CREATE_PRODUCT, 'false');

        // Blocked on branch
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/products', [
                'nama' => 'Kaos Cabang Baru',
                'harga_beli' => 10000,
                'harga_jual' => 15000,
            ]);
        $res->assertStatus(403);

        // Allowed on central
        $resCentral = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/products', [
                'nama' => 'Kaos Pusat Baru',
                'harga_beli' => 10000,
                'harga_jual' => 15000,
            ]);
        $resCentral->assertStatus(201);

        // Turn policy on for branch
        $this->setPolicy(AppSetting::BRANCH_CAN_CREATE_PRODUCT, 'true');
        $resAllowed = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/products', [
                'nama' => 'Kaos Cabang Sukses',
                'harga_beli' => 10000,
                'harga_jual' => 15000,
            ]);
        $resAllowed->assertStatus(201);
    }

    public function test_branch_product_price_and_master_data_policy(): void
    {
        // Disallow price edit on branch
        $this->setPolicy(AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE, 'false');
        $this->setPolicy(AppSetting::BRANCH_CAN_EDIT_MASTER_DATA, 'true');

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'harga_jual' => 25000,
            ]);
        $res->assertStatus(403);

        // But master data is allowed
        $resMaster = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'nama' => 'Produk Uji Diedit',
            ]);
        $resMaster->assertStatus(200);

        // Disallow master data
        $this->setPolicy(AppSetting::BRANCH_CAN_EDIT_MASTER_DATA, 'false');
        $resMasterBlocked = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->putJson("/api/v1/products/{$this->product->uid}", [
                'nama' => 'Produk Uji Gagal Edit',
            ]);
        $resMasterBlocked->assertStatus(403);
    }

    public function test_branch_manual_stock_adjustment_policy(): void
    {
        $this->setPolicy(AppSetting::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT, 'false');

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'alasan' => 'Uji penyesuaian manual',
            ]);
        $res->assertStatus(403);

        // Allowed on central
        $resCentral = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'alasan' => 'Uji penyesuaian manual di pusat',
            ]);
        $resCentral->assertStatus(201);
    }

    public function test_branch_stock_opname_and_approval_policy(): void
    {
        $this->setPolicy(AppSetting::BRANCH_CAN_STOCK_OPNAME, 'false');

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname cabang diblok',
            ]);
        $res->assertStatus(403);

        // Enable opname but require approval
        $this->setPolicy(AppSetting::BRANCH_CAN_STOCK_OPNAME, 'true');
        $this->setPolicy(AppSetting::BRANCH_OPNAME_REQUIRES_APPROVAL, 'true');

        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname cabang boleh buat',
            ]);
        $createRes->assertStatus(201);
        $opnameUid = $createRes->json('data.uid');

        // Add an item so it can finalize
        \App\Models\StockOpnameItem::create([
            'stock_opname_uid' => $opnameUid,
            'product_uid' => $this->product->uid,
            'stok_fisik' => 10,
            'stok_sistem' => 0,
            'selisih' => 10,
        ]);

        // Finalize from branch should be blocked due to approval required
        $finalizeRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson("/api/v1/inventory/opname/{$opnameUid}/finalize");
        $finalizeRes->assertStatus(403);
    }

    public function test_branch_direct_purchase_policy(): void
    {
        $this->setPolicy(AppSetting::BRANCH_CAN_DIRECT_PURCHASE, 'false');

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/purchase/order', [
                'supplier_name' => 'Supplier Luar',
                'tanggal_po' => now()->toDateString(),
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'jumlah' => 10,
                        'harga_beli' => 10000,
                    ],
                ],
            ]);
        $res->assertStatus(403);
    }

    public function test_branch_to_branch_transfer_policy(): void
    {
        $this->setPolicy(AppSetting::BRANCH_CAN_TRANSFER_TO_OTHER_BRANCH, 'false');

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_source' => $this->branchStoreA->uid,
                'store_uid_destination' => $this->branchStoreB->uid,
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 2,
                    ],
                ],
            ]);
        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['store_uid_destination']);

        // Transfer to central is always allowed
        $resCentral = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_source' => $this->branchStoreA->uid,
                'store_uid_destination' => $this->centralStore->uid,
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 1,
                    ],
                ],
            ]);
        $resCentral->assertStatus(201);
    }

    public function test_cashier_discount_and_price_override_policy(): void
    {
        \App\Models\ProductStore::withoutGlobalScope('store')
            ->where('product_uid', $this->product->uid)
            ->where('store_uid', $this->branchStoreA->uid)
            ->update([
                'stok' => 100,
                'harga_beli' => 10000,
                'harga_jual' => 20000,
            ]);

        $this->setPolicy(AppSetting::BRANCH_CAN_APPLY_MANUAL_DISCOUNT, 'false');
        $this->setPolicy(AppSetting::BRANCH_CAN_EDIT_PRICE_AT_CHECKOUT, 'false');

        // Discount blocked
        $resDiscount = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/transactions', [
                'diskon' => 5000,
                'metode_pembayaran' => 'cash',
                'cash_received' => 20000,
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'quantity' => 1,
                    ],
                ],
            ]);
        $resDiscount->assertStatus(422);
        $resDiscount->assertJsonValidationErrors(['diskon']);

        // Price override blocked
        $resPrice = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 25000,
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'quantity' => 1,
                        'harga_satuan' => 25000,
                    ],
                ],
            ]);
        $resPrice->assertStatus(422);
        $resPrice->assertJsonValidationErrors(['items']);

        // Allowed if policy enabled
        $this->setPolicy(AppSetting::BRANCH_CAN_EDIT_PRICE_AT_CHECKOUT, 'true');
        $resPriceAllowed = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->branchStoreA->uid)
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 25000,
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'quantity' => 1,
                        'harga_satuan' => 25000,
                    ],
                ],
            ]);
        $resPriceAllowed->assertStatus(201);
    }
}
