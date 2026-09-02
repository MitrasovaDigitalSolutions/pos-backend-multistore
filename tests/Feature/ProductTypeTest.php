<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductTypeTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $cashierUser;
    protected Category $category;
    protected Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->cashierUser = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');

        $this->category = Category::create(['nama' => 'Ban']);
        $this->brand = Brand::create(['nama' => 'Dunlop']);
    }

    public function test_creating_jasa_product_forces_stock_to_zero(): void
    {
        // 1. Create a service product via API with stock = 10
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/products', [
                'nama' => 'Jasa Cuci Motor',
                'barcode' => '8999999999999',
                'harga_jual' => 25000,
                'is_jasa' => true,
                'stok' => 10, // Try to set stock
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.is_jasa', true)
            ->assertJsonPath('data.stok', 0); // Forced to 0

        $productId = $response->json('data.uid');

        // 2. Update service product via API to try setting stock to 20
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/products/{$productId}", [
                'stok' => 20,
            ]);

        // Note: product update request doesn't validate 'stok' since stock is managed via movements,
        // but model saving observer should force it to 0.
        $this->assertEquals(0, Product::find($productId)->stok);
    }

    public function test_checkout_jasa_product_bypasses_stock_checks(): void
    {
        $jasaProduct = Product::create([
            'nama' => 'Jasa Balancing',
            'harga_beli' => 5000,
            'harga_jual' => 50000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // Check stock is 0
        $this->assertEquals(0, $jasaProduct->stok);

        // Perform checkout for 5 units of service (even though stock is 0)
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 250000,
                'items' => [
                    ['product_uid' => $jasaProduct->uid, 'quantity' => 5],
                ],
            ]);

        $response->assertCreated();
        
        // Product stock should remain 0
        $this->assertEquals(0, $jasaProduct->fresh()->stok);

        // No StockMovement should be created for this sale
        $movementsCount = StockMovement::where('product_uid', $jasaProduct->uid)->count();
        $this->assertEquals(0, $movementsCount);
    }

    public function test_stock_adjustments_reject_jasa_products(): void
    {
        $jasaProduct = Product::create([
            'nama' => 'Jasa Spooring',
            'harga_beli' => 10000,
            'harga_jual' => 100000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // Try to perform a manual stock adjustment for a service product
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/inventory/adjustment', [
                'product_uid' => $jasaProduct->uid,
                'kuantitas' => 5,
                'alasan' => 'Manual adjust',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['product_uid']);
    }

    public function test_stock_opname_rejects_jasa_products(): void
    {
        $jasaProduct = Product::create([
            'nama' => 'Jasa Spooring',
            'harga_beli' => 10000,
            'harga_jual' => 100000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // 1. Try to create stock opname draft with a service product
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/inventory/opname', [
                'catatan' => 'Opname test',
                'items' => [
                    [
                        'product_uid' => $jasaProduct->uid,
                        'stok_fisik' => 10,
                        'alasan' => 'Opname service item',
                    ]
                ]
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_uid']);

        // 2. Try to update items on draft with a service product
        $draft = \App\Models\StockOpname::create([
            'nomor_opname' => 'OPN-TEST',
            'status' => 'draft',
            'user_uid' => $this->adminUser->uid,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/inventory/opname/{$draft->uid}/items", [
                'items' => [
                    [
                        'product_uid' => $jasaProduct->uid,
                        'stok_fisik' => 10,
                        'alasan' => 'Opname service item',
                    ]
                ]
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_uid']);
    }

    public function test_stock_receiving_updates_pricing_but_bypasses_stock_for_jasa(): void
    {
        $jasaProduct = Product::create([
            'nama' => 'Jasa Cuci Kolong',
            'harga_beli' => 2000,
            'harga_jual' => 20000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // Create a draft receiving
        $receiving = StockReceiving::create([
            'nomor_penerimaan' => 'RCV-TEST',
            'status' => 'draft',
            'user_uid' => $this->adminUser->uid,
        ]);

        $receiving->items()->create([
            'product_uid' => $jasaProduct->uid,
            'kuantitas' => 10,
            'harga_beli' => 5000, // New higher cost price
            'update_harga_jual' => true,
            'harga_jual_baru' => 30000, // New higher selling price
        ]);

        // Complete the receiving
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$receiving->uid}/complete");

        $response->assertOk();

        // 1. Verify pricing was updated
        $jasaProduct->refresh();
        $this->assertEquals(5000, $jasaProduct->harga_beli);
        $this->assertEquals(30000, $jasaProduct->harga_jual);

        // 2. Verify stock remains 0
        $this->assertEquals(0, $jasaProduct->stok);

        // 3. Verify no stock movement was logged
        $movementsCount = StockMovement::where('product_uid', $jasaProduct->uid)->count();
        $this->assertEquals(0, $movementsCount);
    }

    public function test_reports_summary_excludes_jasa_from_top_profit(): void
    {
        // 1. Create a service product
        $jasaProduct = Product::create([
            'nama' => 'Jasa Service Super',
            'harga_beli' => 0, // 0 cost
            'harga_jual' => 200000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // 2. Create a physical product
        $goodsProduct = Product::create([
            'nama' => 'Oli Mobil Castrol',
            'harga_beli' => 50000,
            'harga_jual' => 80000, // Profit: 30000
            'stok' => 10,
            'is_jasa' => false,
            'status' => 'active',
        ]);

        // Checkout 1 unit of service (Revenue/Profit: 200000)
        // Checkout 1 unit of physical product (Revenue: 80000, Profit: 30000)
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 300000,
                'items' => [
                    ['product_uid' => $jasaProduct->uid, 'quantity' => 1],
                    ['product_uid' => $goodsProduct->uid, 'quantity' => 1],
                ],
            ])->assertCreated();

        // Fetch reports summary
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/summary');

        $response->assertOk();

        // top_products_by_quantity should include the service product (since it has quantity 1)
        $response->assertJsonFragment(['product_name' => 'Jasa Service Super']);

        // top_products_by_profit should EXCLUDE the service product
        // and only have the physical product 'Oli Mobil Castrol' in it.
        $profitProducts = collect($response->json('data.top_products_by_profit'))->pluck('product_name');
        $this->assertTrue($profitProducts->contains('Oli Mobil Castrol'));
        $this->assertFalse($profitProducts->contains('Jasa Service Super'));
    }

    public function test_barcode_lookup_can_filter_by_is_jasa(): void
    {
        Product::create([
            'nama' => 'Jasa Cuci Karpet',
            'barcode' => 'SRV-001',
            'harga_beli' => 0,
            'harga_jual' => 50000,
            'is_jasa' => true,
            'is_raw_material' => false,
            'status' => 'active',
        ]);

        Product::create([
            'nama' => 'Sabun Cuci Karpet',
            'barcode' => 'SRV-002',
            'harga_beli' => 10000,
            'harga_jual' => 20000,
            'is_jasa' => false,
            'is_raw_material' => false,
            'status' => 'active',
        ]);

        // Search without filter returns matches
        $resAll = $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/products/barcode/SRV?global=1');
        $resAll->assertOk();
        $this->assertCount(2, $resAll->json('data'));

        // Search with is_jasa=1
        $resJasa = $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/products/barcode/SRV?global=1&is_jasa=1');
        $resJasa->assertOk();
        $this->assertCount(1, $resJasa->json('data'));
        $this->assertSame('Jasa Cuci Karpet', $resJasa->json('data.0.nama'));

        // Search with is_jasa=0
        $resBarang = $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/products/barcode/SRV?global=1&is_jasa=0');
        $resBarang->assertOk();
        $this->assertCount(1, $resBarang->json('data'));
        $this->assertSame('Sabun Cuci Karpet', $resBarang->json('data.0.nama'));
    }
}
