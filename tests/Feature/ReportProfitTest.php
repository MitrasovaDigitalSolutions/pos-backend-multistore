<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportProfitTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 3, 'nama' => 'Kas Bank', 'tipe' => 'bank', 'saldo' => 0]);

        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID, 'value' => 1]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID, 'value' => 2]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_BANK_UID, 'value' => 3]);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');
    }

    public function test_checkout_captures_harga_beli(): void
    {
        $product = Product::create([
            'nama' => 'Beras Premium',
            'merek' => 'Raja',
            'stok' => 50,
            'harga_beli' => 6000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 50000,
                'diskon' => 2000,
                'pajak' => 1000,
                'items' => [
                    ['product_uid' => $product->uid, 'quantity' => 3],
                ],
            ]);

        $response->assertCreated();

        $this->assertDatabaseHas('sale_items', [
            'product_uid' => $product->uid,
            'harga_beli' => 6000,
            'harga_satuan' => 10000,
            'kuantitas' => 3,
            'subtotal' => 30000,
        ]);
    }

    public function test_historical_harga_beli_integrity(): void
    {
        $product = Product::create([
            'nama' => 'Beras Premium',
            'merek' => 'Raja',
            'stok' => 50,
            'harga_beli' => 6000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 20000,
                'diskon' => 0,
                'pajak' => 0,
                'items' => [
                    ['product_uid' => $product->uid, 'quantity' => 1],
                ],
            ]);

        $response->assertCreated();

        // Update product's cost price
        $product->update(['harga_beli' => 7500]);

        // Verify the existing sale item cost price remains 6000
        $this->assertDatabaseHas('sale_items', [
            'product_uid' => $product->uid,
            'harga_beli' => 6000,
        ]);
    }

    public function test_summary_and_daily_reports_calculate_profit_metrics(): void
    {
        // 1. Create two products with cost prices
        $productA = Product::create([
            'nama' => 'Product A',
            'merek' => 'Brand',
            'stok' => 100,
            'harga_beli' => 5000,
            'harga' => 10000,
            'status' => 'active',
        ]);

        $productB = Product::create([
            'nama' => 'Product B',
            'merek' => 'Brand',
            'stok' => 100,
            'harga_beli' => 3000,
            'harga' => 5000,
            'status' => 'active',
        ]);

        // 2. Perform checkout
        // Sale 1: 2 of Product A, 3 of Product B. Discount = 2000, Tax = 1000.
        // Gross subtotal: (2 * 10000) + (3 * 5000) = 35000
        // Net sales total: 35000 - 2000 + 1000 = 34000
        // COGS: (2 * 5000) + (3 * 3000) = 19000
        // Gross Profit: Gross Sales (35000) - Discount (2000) - COGS (19000) = 14000
        // Margin: (14000 / 34000) * 100 = 41.18%
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'card',
                'diskon' => 2000,
                'pajak' => 1000,
                'items' => [
                    ['product_uid' => $productA->uid, 'quantity' => 2],
                    ['product_uid' => $productB->uid, 'quantity' => 3],
                ],
            ])->assertCreated();

        // Test Summary Report
        $summaryResponse = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/summary');

        $summaryResponse->assertOk()
            ->assertJsonPath('data.gross_sales', 35000)
            ->assertJsonPath('data.discount_total', 2000)
            ->assertJsonPath('data.net_sales', 34000)
            ->assertJsonPath('data.total_cogs', 19000)
            ->assertJsonPath('data.gross_profit', 14000)
            ->assertJsonPath('data.profit_margin', 41.18);

        // Verify top products in summary
        // Product A: quantity 2, revenue 20000, cogs 10000 -> profit 10000, margin 50.00%
        // Product B: quantity 3, revenue 15000, cogs 9000 -> profit 6000, margin 40.00%
        $summaryResponse->assertJsonFragment([
            'product_name' => 'Product A',
            'quantity' => 2,
            'revenue' => 20000,
            'profit' => 10000,
            'profit_margin' => 50.00,
        ])->assertJsonFragment([
            'product_name' => 'Product B',
            'quantity' => 3,
            'revenue' => 15000,
            'profit' => 6000,
            'profit_margin' => 40.00,
        ]);

        // Test Daily Report
        $dailyResponse = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/sales/daily?date=' . now()->toDateString());

        $dailyResponse->assertOk()
            ->assertJsonPath('data.total_sales', 34000)
            ->assertJsonPath('data.total_cogs', 19000)
            ->assertJsonPath('data.gross_profit', 14000)
            ->assertJsonPath('data.profit_margin', 41.18);

        // Verify top products in daily
        $dailyResponse->assertJsonFragment([
            'product_name' => 'Product A',
            'quantity' => 2,
            'revenue' => 20000,
            'profit' => 10000,
            'profit_margin' => 50.00,
        ])->assertJsonFragment([
            'product_name' => 'Product B',
            'quantity' => 3,
            'revenue' => 15000,
            'profit' => 6000,
            'profit_margin' => 40.00,
        ]);
    }
}
