<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ExpenseReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected CashAccount $cashAccount;
    protected ExpenseCategory $recurringCategory;
    protected ExpenseCategory $oneTimeCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->cashAccount = CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 10000000]);

        $this->recurringCategory = ExpenseCategory::create([
            'nama' => 'Wifi',
            'is_recurring' => true,
        ]);

        $this->oneTimeCategory = ExpenseCategory::create([
            'nama' => 'Komputer',
            'is_recurring' => false,
        ]);

        $this->adminUser = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');
    }

    public function test_expenses_are_integrated_in_report_summary(): void
    {
        // Create product for relation constraint
        $product = Product::create([
            'nama' => 'Buku',
            'barcode' => '12345678',
            'stok' => 10,
            'harga_beli' => 60000,
            'harga_jual' => 100000,
            'status' => 'active',
        ]);

        // 1. Create a sale (gross profit: 100,000)
        // Set up sale details or mock profit directly
        $sale = Sale::create([
            'nomor_transaksi' => 'TRX-101',
            'subtotal' => 100000,
            'total' => 100000,
            'metode_pembayaran' => 'cash',
            'status' => 'completed',
            'user_uid' => $this->adminUser->uid,
        ]);
        $sale->items()->create([
            'product_uid' => $product->uid,
            'nama_produk' => 'Buku',
            'kuantitas' => 1,
            'harga_beli' => 60000, // cogs: 60k
            'harga_jual' => 100000,
            'harga_satuan' => 100000,
            'subtotal' => 100000,
        ]);

        // Gross Profit: 100,000 - 60,000 = 40,000

        // 2. Create operational expenses (total: 30,000)
        // Recurring: 10k
        Expense::create([
            'expense_category_uid' => $this->recurringCategory->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 10000,
            'tanggal' => Carbon::now()->toDateString(),
            'user_uid' => $this->adminUser->uid,
        ]);
        // One-time: 20k
        Expense::create([
            'expense_category_uid' => $this->oneTimeCategory->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 20000,
            'tanggal' => Carbon::now()->toDateString(),
            'user_uid' => $this->adminUser->uid,
        ]);

        // Fetch summary
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/summary');

        $response->assertOk()
            ->assertJsonPath('data.total_expenses', 30000)
            ->assertJsonPath('data.total_recurring_expenses', 10000)
            ->assertJsonPath('data.total_one_time_expenses', 20000)
            ->assertJsonPath('data.net_profit', 10000); // 40k gross profit - 30k expenses = 10k net profit
    }

    public function test_expenses_are_integrated_in_chart_histories(): void
    {
        $dateStr = Carbon::now()->toDateString();

        // Log an expense today
        Expense::create([
            'expense_category_uid' => $this->recurringCategory->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 50000,
            'tanggal' => $dateStr,
            'user_uid' => $this->adminUser->uid,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/chart-histories?interval=daily');

        $response->assertOk();

        // Search for today's date in chart output
        $chartData = collect($response->json('data'))->keyBy('date');
        $this->assertTrue($chartData->has($dateStr));
        $this->assertEquals(50000, $chartData->get($dateStr)['expenses']);
    }
}
