<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Category;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['id' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');
    }

    public function test_transaction_show_endpoint_uses_sale_id(): void
    {
        $product = Product::create([
            'nama' => 'Product A',
            'merek' => 'Brand',
            'stok' => 10,
            'harga_beli' => 5000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 10000,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
            ]);

        $response->assertCreated();
        $saleId = $response->json('data.id');

        // Test show detail with integer sale_id
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/transactions/{$saleId}")
            ->assertOk()
            ->assertJsonPath('data.id', $saleId);

        // Test show detail with string transaction number (nomor_transaksi)
        $nomorTransaksi = $response->json('data.nomor_transaksi');
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/transactions/{$nomorTransaksi}")
            ->assertOk()
            ->assertJsonPath('data.nomor_transaksi', $nomorTransaksi);

        // Test show detail with string offline_id (UUID)
        $offlineId = \Illuminate\Support\Str::uuid();
        $sale = Sale::find($saleId);
        $sale->update(['offline_id' => $offlineId]);
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/transactions/{$offlineId}")
            ->assertOk()
            ->assertJsonPath('data.offline_id', $offlineId->toString());

        // Test show detail with invalid sale_id returns 404
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/transactions/99999")
            ->assertNotFound();

        // Test show detail with invalid string sale_id returns 404
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/v1/transactions/nonexistent-trx-id")
            ->assertNotFound();
    }

    public function test_transaction_index_has_filters_sorting_and_pagination(): void
    {
        $product = Product::create([
            'nama' => 'Product A',
            'merek' => 'Brand',
            'stok' => 100,
            'harga_beli' => 5000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        // Create 3 completed card transactions
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($this->adminUser, 'sanctum')
                ->postJson('/api/v1/transactions', [
                    'metode_pembayaran' => 'card',
                    'items' => [['product_id' => $product->id, 'quantity' => 1]],
                ])->assertCreated();
        }

        // Create 2 completed cash transactions
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($this->adminUser, 'sanctum')
                ->postJson('/api/v1/transactions', [
                    'metode_pembayaran' => 'cash',
                    'cash_received' => 20000,
                    'items' => [['product_id' => $product->id, 'quantity' => 1]],
                ])->assertCreated();
        }

        // 1. Test pagination
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/transactions?per_page=2');
        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5);

        // 2. Test filter by payment method card
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/transactions?payment_method=card');
        $response->assertOk()
            ->assertJsonCount(3, 'data');

        // 3. Test filter by payment method cash
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/transactions?payment_method=cash');
        $response->assertOk()
            ->assertJsonCount(2, 'data');

        // 4. Test sorting by total desc
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/transactions?sort_by=total&sort_order=desc');
        $response->assertOk();
    }

    public function test_reports_summary_returns_separated_top_products_and_categories(): void
    {
        $categoryA = Category::create(['nama' => 'Category A']);
        $categoryB = Category::create(['nama' => 'Category B']);

        $productA = Product::create([
            'nama' => 'Product A',
            'merek' => 'Brand',
            'category_id' => $categoryA->id,
            'stok' => 100,
            'harga_beli' => 5000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        $productB = Product::create([
            'nama' => 'Product B',
            'merek' => 'Brand',
            'category_id' => $categoryB->id,
            'stok' => 100,
            'harga_beli' => 2000,
            'harga' => 6000,
            'status' => 'active',
        ]);

        // Checkout 2 of Product A (Revenue 20000, Profit 10000, Category A)
        // Checkout 5 of Product B (Revenue 30000, Profit 20000, Category B)
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'card',
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 2],
                    ['product_id' => $productB->id, 'quantity' => 5],
                ],
            ])->assertCreated();

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/summary');

        $response->assertOk()
            // Check top products by quantity: Product B (5) then Product A (2)
            ->assertJsonPath('data.top_products_by_quantity.0.product_name', 'Product B')
            ->assertJsonPath('data.top_products_by_quantity.0.quantity', 5)
            ->assertJsonPath('data.top_products_by_quantity.1.product_name', 'Product A')
            ->assertJsonPath('data.top_products_by_quantity.1.quantity', 2)
            // Check top products by profit: Product B (20000 profit) then Product A (10000 profit)
            ->assertJsonPath('data.top_products_by_profit.0.product_name', 'Product B')
            ->assertJsonPath('data.top_products_by_profit.0.profit', 20000)
            ->assertJsonPath('data.top_products_by_profit.1.product_name', 'Product A')
            ->assertJsonPath('data.top_products_by_profit.1.profit', 10000)
            // Check top categories
            ->assertJsonPath('data.top_categories.0.category_name', 'Category B')
            ->assertJsonPath('data.top_categories.0.quantity', 5)
            ->assertJsonPath('data.top_categories.1.category_name', 'Category A')
            ->assertJsonPath('data.top_categories.1.quantity', 2);
    }

    public function test_chart_histories_supports_daily_weekly_and_monthly(): void
    {
        $product = Product::create([
            'nama' => 'Product A',
            'merek' => 'Brand',
            'stok' => 100,
            'harga_beli' => 4000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        // Create transactions on different dates
        $date1 = now()->subDays(15);
        $date2 = now()->subDays(5);

        // Transaction 1 (15 days ago): 2 units -> Net Sales 20000, COGS 8000, Gross Profit 12000
        $sale1 = Sale::create([
            'store_id' => $this->adminUser->store_id,
            'user_id' => $this->adminUser->id,
            'nomor_transaksi' => 'TRX-OLD1',
            'status' => 'completed',
            'subtotal' => 20000,
            'diskon' => 0,
            'pajak' => 0,
            'total' => 20000,
            'metode_pembayaran' => 'card',
        ]);
        $sale1->items()->create([
            'product_id' => $product->id,
            'nama_produk' => $product->nama,
            'barcode' => $product->barcode,
            'harga_satuan' => 10000,
            'harga_beli' => 4000,
            'kuantitas' => 2,
            'subtotal' => 20000,
        ]);
        \Illuminate\Support\Facades\DB::table('sales')->where('id', $sale1->id)->update(['created_at' => $date1, 'updated_at' => $date1]);
        \Illuminate\Support\Facades\DB::table('sale_items')->where('sale_id', $sale1->id)->update(['created_at' => $date1, 'updated_at' => $date1]);

        // Transaction 2 (5 days ago): 1 unit -> Net Sales 10000, COGS 4000, Gross Profit 6000
        $sale2 = Sale::create([
            'store_id' => $this->adminUser->store_id,
            'user_id' => $this->adminUser->id,
            'nomor_transaksi' => 'TRX-OLD2',
            'status' => 'completed',
            'subtotal' => 10000,
            'diskon' => 0,
            'pajak' => 0,
            'total' => 10000,
            'metode_pembayaran' => 'cash',
        ]);
        $sale2->items()->create([
            'product_id' => $product->id,
            'nama_produk' => $product->nama,
            'barcode' => $product->barcode,
            'harga_satuan' => 10000,
            'harga_beli' => 4000,
            'kuantitas' => 1,
            'subtotal' => 10000,
        ]);
        \Illuminate\Support\Facades\DB::table('sales')->where('id', $sale2->id)->update(['created_at' => $date2, 'updated_at' => $date2]);
        \Illuminate\Support\Facades\DB::table('sale_items')->where('sale_id', $sale2->id)->update(['created_at' => $date2, 'updated_at' => $date2]);

        // 1. Test Daily Chart Histories
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/chart-histories?interval=daily&from=' . now()->subDays(20)->toDateString() . '&to=' . now()->toDateString());

        $response->assertOk()
            ->assertJsonCount(21, 'data'); // 21 days padded

        // Find the record for date1
        $response->assertJsonFragment([
            'date' => $date1->toDateString(),
            'net_sales' => 20000,
            'gross_profit' => 12000,
        ]);

        // Find the record for date2
        $response->assertJsonFragment([
            'date' => $date2->toDateString(),
            'net_sales' => 10000,
            'gross_profit' => 6000,
        ]);

        // 2. Test Weekly Chart Histories
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/chart-histories?interval=weekly&from=' . now()->subDays(20)->toDateString() . '&to=' . now()->toDateString());

        $response->assertOk();

        // 3. Test Monthly Chart Histories
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/chart-histories?interval=monthly&from=' . now()->subMonths(2)->toDateString() . '&to=' . now()->toDateString());

        $response->assertOk();
    }

    public function test_sales_jasa_vs_product_endpoint(): void
    {
        // 1. Create a service product (is_jasa = true)
        $jasaProduct = Product::create([
            'nama' => 'Service Jasa Cuci Mobil',
            'merek' => 'Clean',
            'stok' => 0,
            'harga_beli' => 0,
            'harga' => 50000,
            'is_jasa' => true,
            'status' => 'active',
        ]);

        // 2. Create a physical product (is_jasa = false)
        $physicalProduct = Product::create([
            'nama' => 'Oli Mesin Pertamina',
            'merek' => 'Pertamina',
            'stok' => 100,
            'harga_beli' => 40000,
            'harga' => 60000,
            'is_jasa' => false,
            'status' => 'active',
        ]);

        // 3. Create completed sale for both products
        $date = now()->subDays(2);
        
        $sale = Sale::create([
            'store_id' => $this->adminUser->store_id,
            'user_id' => $this->adminUser->id,
            'nomor_transaksi' => 'TRX-JASA-PRODUCT-TEST',
            'status' => 'completed',
            'subtotal' => 110000,
            'diskon' => 0,
            'pajak' => 0,
            'total' => 110000,
            'metode_pembayaran' => 'cash',
        ]);

        $sale->items()->create([
            'product_id' => $jasaProduct->id,
            'nama_produk' => $jasaProduct->nama,
            'barcode' => $jasaProduct->barcode,
            'harga_satuan' => 50000,
            'harga_beli' => 0,
            'kuantitas' => 1,
            'subtotal' => 50000,
        ]);

        $sale->items()->create([
            'product_id' => $physicalProduct->id,
            'nama_produk' => $physicalProduct->nama,
            'barcode' => $physicalProduct->barcode,
            'harga_satuan' => 60000,
            'harga_beli' => 40000,
            'kuantitas' => 1,
            'subtotal' => 60000,
        ]);

        // Override created_at for sales and items to ensure consistency
        \Illuminate\Support\Facades\DB::table('sales')->where('id', $sale->id)->update(['created_at' => $date, 'updated_at' => $date]);
        \Illuminate\Support\Facades\DB::table('sale_items')->where('sale_id', $sale->id)->update(['created_at' => $date, 'updated_at' => $date]);

        // 4. Send request to endpoint
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/sales/jasa-vs-product?from=' . now()->subDays(5)->toDateString() . '&to=' . now()->toDateString());

        $response->assertOk()
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'summary' => [
                        'total_jasa_sales',
                        'total_product_sales',
                        'total_jasa_quantity',
                        'total_product_quantity',
                    ],
                    'chart' => [
                        '*' => [
                            'date',
                            'jasa_sales',
                            'product_sales',
                            'jasa_quantity',
                            'product_quantity',
                        ]
                    ]
                ]
            ]);

        // Verify summary values
        $this->assertEquals(50000, $response->json('data.summary.total_jasa_sales'));
        $this->assertEquals(60000, $response->json('data.summary.total_product_sales'));
        $this->assertEquals(1, $response->json('data.summary.total_jasa_quantity'));
        $this->assertEquals(1, $response->json('data.summary.total_product_quantity'));

        // Verify chart values for the specific date
        $chart = $response->json('data.chart');
        $dateFound = false;
        foreach ($chart as $item) {
            if ($item['date'] === $date->toDateString()) {
                $this->assertEquals(50000, $item['jasa_sales']);
                $this->assertEquals(60000, $item['product_sales']);
                $this->assertEquals(1, $item['jasa_quantity']);
                $this->assertEquals(1, $item['product_quantity']);
                $dateFound = true;
                break;
            }
        }
        $this->assertTrue($dateFound, "Did not find chart record for date " . $date->toDateString());
    }
}
