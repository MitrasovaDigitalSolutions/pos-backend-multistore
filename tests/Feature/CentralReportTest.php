<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Centralized multi-store reporting (Dashboard Laporan Terpusat).
 *
 * These endpoints aggregate data across ALL branches and deliberately do NOT
 * require an X-Store-UID header — the service bypasses the BelongsToStore
 * global scope entirely. The rest of the suite runs with MULTISTORE_ENABLED
 * off (phpunit.xml default); the aggregation logic is independent of that
 * flag, so this class keeps the default.
 */
class CentralReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Store $pusat;
    protected Store $storeA;
    protected Store $storeB;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);

        $this->admin = User::create([
            'name' => 'Admin Pusat',
            'username' => 'admin_pusat',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->pusat = $this->makeStore('Pusat', true);
        $this->storeA = $this->makeStore('Cabang A');
        $this->storeB = $this->makeStore('Cabang B');

        $this->product = Product::create([
            'nama' => 'Produk Test',
            'merek' => 'Brand',
            'stok' => 0,
            'harga_beli' => 5000,
            'harga' => 10000,
            'status' => 'active',
        ]);
    }

    private function makeStore(string $nama, bool $central = false): Store
    {
        return Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => $nama,
            'is_active' => true,
            'is_central' => $central,
        ]);
    }

    private function makeSale(Store $store, array $attrs, array $items = []): Sale
    {
        $sale = Sale::create(array_merge([
            'store_uid' => $store->uid,
            'user_uid' => $this->admin->uid,
            'nomor_transaksi' => 'TRX-' . Str::uuid(),
            'status' => 'completed',
            'subtotal' => 0,
            'diskon' => 0,
            'pajak' => 0,
            'total' => 0,
            'metode_pembayaran' => 'cash',
        ], $attrs));

        foreach ($items as $item) {
            $sale->items()->create([
                'product_uid' => $this->product->uid,
                'nama_produk' => $this->product->nama,
                'barcode' => $this->product->barcode,
                'harga_satuan' => $item['harga_satuan'],
                'harga_beli' => $item['harga_beli'],
                'kuantitas' => $item['kuantitas'],
                'subtotal' => $item['subtotal'],
            ]);
        }

        return $sale;
    }

    private function makeExpense(Store $store, int $amount, string $status = 'completed'): Expense
    {
        // store_uid is not mass-assignable; in production it is stamped by the
        // StoreContext creating hook, so we set it directly here.
        $expense = Expense::create([
            'cash_account_uid' => 1,
            'amount' => $amount,
            'tanggal' => now()->toDateString(),
            'status' => $status,
        ]);
        $expense->store_uid = $store->uid;
        $expense->save();

        return $expense;
    }

    private function makeStock(Store $store, int $stok, int $hargaBeli, bool $isJasa = false): void
    {
        $product = Product::create([
            'nama' => 'Produk ' . Str::random(6),
            'merek' => 'Brand',
            'stok' => 0,
            'harga_beli' => $hargaBeli,
            'harga' => $hargaBeli + 1000,
            'is_jasa' => $isJasa,
            'status' => 'active',
        ]);

        ProductStore::create([
            'product_uid' => $product->uid,
            'store_uid' => $store->uid,
            'stok' => $stok,
            'harga_beli' => $hargaBeli,
            'harga_jual' => $hargaBeli + 1000,
            'status' => 'active',
        ]);
    }

    public function test_overview_aggregates_sales_and_expenses_across_stores(): void
    {
        // Cabang A: subtotal 120.000 - diskon 20.000 -> net 100.000; COGS 4.000 x 5 = 20.000
        $this->makeSale($this->storeA, [
            'subtotal' => 120000,
            'diskon' => 20000,
            'diskon_grosir' => 0,
            'total' => 100000,
        ], [
            ['harga_satuan' => 10000, 'harga_beli' => 4000, 'kuantitas' => 5, 'subtotal' => 50000],
        ]);

        // Cabang B: subtotal 60.000 - diskon 10.000 -> net 50.000; COGS 2.000 x 5 = 10.000
        $this->makeSale($this->storeB, [
            'subtotal' => 60000,
            'diskon' => 10000,
            'diskon_grosir' => 0,
            'total' => 50000,
        ], [
            ['harga_satuan' => 6000, 'harga_beli' => 2000, 'kuantitas' => 5, 'subtotal' => 30000],
        ]);

        $this->makeExpense($this->storeA, 15000);
        $this->makeExpense($this->storeB, 5000);
        // Voided expenses must NOT count toward the consolidated totals
        $this->makeExpense($this->storeB, 999999, 'void');

        // No X-Store-UID header — HQ view of every branch
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/overview');

        $response->assertOk()
            ->assertJsonPath('data.sales_count', 2)
            ->assertJsonPath('data.gross_sales', 180000)
            ->assertJsonPath('data.discount_total', 30000)
            ->assertJsonPath('data.net_sales', 150000)
            ->assertJsonPath('data.total_cogs', 30000)
            ->assertJsonPath('data.gross_profit', 120000)
            ->assertJsonPath('data.profit_margin', 80) // PHP 8.4 json-encodes whole floats as int
            ->assertJsonPath('data.total_expenses', 20000)
            ->assertJsonPath('data.net_profit', 100000)
            ->assertJsonCount(3, 'data.stores'); // every active store, including Pusat (zero row)

        // Per-store breakdown includes every branch, highest sales first
        $this->assertEquals('Cabang A', $response->json('data.stores.0.store_name'));
        $this->assertEquals(100000, $response->json('data.stores.0.net_sales'));
        $this->assertEquals(50000, $response->json('data.stores.1.net_sales'));
        $this->assertEquals(0, $response->json('data.stores.2.net_sales'));
    }

    public function test_overview_filters_by_stores_param(): void
    {
        $this->makeSale($this->storeA, ['subtotal' => 120000, 'diskon' => 20000, 'total' => 100000], [
            ['harga_satuan' => 10000, 'harga_beli' => 4000, 'kuantitas' => 5, 'subtotal' => 50000],
        ]);
        $this->makeSale($this->storeB, ['subtotal' => 60000, 'diskon' => 10000, 'total' => 50000], [
            ['harga_satuan' => 6000, 'harga_beli' => 2000, 'kuantitas' => 5, 'subtotal' => 30000],
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/overview?stores=' . $this->storeA->uid);

        $response->assertOk()
            ->assertJsonPath('data.net_sales', 100000)
            ->assertJsonCount(1, 'data.stores')
            ->assertJsonPath('data.stores.0.store_name', 'Cabang A');
    }

    public function test_stores_comparison_includes_inventory_and_average_transaction(): void
    {
        $this->makeSale($this->storeA, ['subtotal' => 120000, 'diskon' => 20000, 'total' => 100000], [
            ['harga_satuan' => 10000, 'harga_beli' => 4000, 'kuantitas' => 5, 'subtotal' => 50000],
        ]);
        $this->makeSale($this->storeB, ['subtotal' => 60000, 'diskon' => 10000, 'total' => 50000], [
            ['harga_satuan' => 6000, 'harga_beli' => 2000, 'kuantitas' => 5, 'subtotal' => 30000],
        ]);
        $this->makeExpense($this->storeA, 10000);

        $this->makeStock($this->storeA, 10, 5000);   // 10 x 5.000 = 50.000
        $this->makeStock($this->storeB, 5, 10000);   // 5 x 10.000 = 50.000
        $this->makeStock($this->storeB, 100, 1000, true); // jasa -> excluded from inventory

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/stores');

        $response->assertOk()
            ->assertJsonPath('data.stores.0.store_name', 'Cabang A')
            ->assertJsonPath('data.stores.0.average_transaction_value', 100000)
            ->assertJsonPath('data.stores.0.stock_value', 50000)
            ->assertJsonPath('data.stores.1.stock_value', 50000)
            ->assertJsonPath('data.totals.net_sales', 150000)
            ->assertJsonPath('data.totals.stock_value', 100000);
    }

    public function test_sales_trend_consolidated_and_per_store(): void
    {
        $dateOld = now()->subDays(2);

        $saleA = $this->makeSale($this->storeA, ['subtotal' => 120000, 'diskon' => 20000, 'total' => 100000], [
            ['harga_satuan' => 10000, 'harga_beli' => 4000, 'kuantitas' => 5, 'subtotal' => 50000],
        ]);
        $saleB = $this->makeSale($this->storeB, ['subtotal' => 60000, 'diskon' => 10000, 'total' => 50000], [
            ['harga_satuan' => 6000, 'harga_beli' => 2000, 'kuantitas' => 5, 'subtotal' => 30000],
        ]);

        foreach ([$saleA, $saleB] as $sale) {
            DB::table('sales')->where('uid', $sale->uid)->update(['created_at' => $dateOld, 'updated_at' => $dateOld]);
            DB::table('sale_items')->where('sale_uid', $sale->uid)->update(['created_at' => $dateOld, 'updated_at' => $dateOld]);
        }

        $this->makeSale($this->storeA, ['subtotal' => 20000, 'diskon' => 0, 'total' => 20000], [
            ['harga_satuan' => 10000, 'harga_beli' => 5000, 'kuantitas' => 2, 'subtotal' => 20000],
        ]);

        $from = now()->subDays(5)->toDateString();
        $to = now()->toDateString();

        // Consolidated series
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/central/sales-trend?interval=daily&from={$from}&to={$to}");

        $response->assertOk()
            ->assertJsonPath('data.interval', 'daily')
            ->assertJsonCount(6, 'data.series')
            ->assertJsonFragment(['date' => $dateOld->toDateString(), 'net_sales' => 150000])
            ->assertJsonFragment(['date' => now()->toDateString(), 'net_sales' => 20000]);

        // Per-store series
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/central/sales-trend?interval=daily&from={$from}&to={$to}&by_store=1");

        $response->assertOk()
            ->assertJsonPath('data.by_store', true)
            ->assertJsonCount(3, 'data.stores'); // Pusat + Cabang A + Cabang B, each with a (possibly zero) series

        $storeASeries = collect($response->json('data.stores'))->firstWhere('store_uid', $this->storeA->uid);
        $this->assertNotNull($storeASeries);
        $oldDay = collect($storeASeries['data'])->firstWhere('date', $dateOld->toDateString());
        $this->assertEquals(100000, $oldDay['net_sales']);
    }

    public function test_inventory_returns_stock_value_per_store(): void
    {
        $this->makeStock($this->storeA, 10, 5000);   // 50.000
        $this->makeStock($this->storeB, 5, 10000);   // 50.000
        $this->makeStock($this->storeB, 100, 1000, true); // jasa -> excluded

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/inventory');

        $response->assertOk()
            ->assertJsonCount(3, 'data.stores') // Pusat + Cabang A + Cabang B
            ->assertJsonPath('data.totals.stock_value', 100000)
            ->assertJsonPath('data.totals.total_qty', 15)
            ->assertJsonPath('data.totals.sku_count', 2);
    }

    public function test_central_stores_print_returns_pdf(): void
    {
        $this->makeSale($this->storeA, ['subtotal' => 120000, 'diskon' => 20000, 'total' => 100000], [
            ['harga_satuan' => 10000, 'harga_beli' => 4000, 'kuantitas' => 5, 'subtotal' => 50000],
        ]);
        $this->makeExpense($this->storeA, 10000);
        $this->makeStock($this->storeA, 10, 5000);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/print/stores');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_central_stores_print_supports_paper_options(): void
    {
        $this->makeStock($this->storeA, 5, 1000);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/central/print/stores?paper_size=F4&orientation=landscape');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_central_reports_require_view_reports_permission(): void
    {
        $kasir = User::create([
            'name' => 'Kasir',
            'username' => 'kasir_' . uniqid(),
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $kasir->assignRole('kasir');

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/reports/central/overview')
            ->assertForbidden();

        $this->actingAs($kasir, 'sanctum')
            ->getJson('/api/v1/reports/central/print/stores')
            ->assertForbidden();
    }
}
