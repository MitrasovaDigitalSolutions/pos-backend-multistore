<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ExpenseManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $managerUser;
    protected User $supervisorUser;
    protected User $cashierUser;
    protected CashAccount $cashAccount;
    protected ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->cashAccount = CashAccount::create(['uid' => 1, 'nama' => 'Kas Register Utama', 'tipe' => 'cash', 'saldo' => 1000000]);
        CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 5000000]);

        $this->category = ExpenseCategory::create([
            'nama' => 'Wifi',
            'keterangan' => 'Tagihan internet',
            'is_recurring' => true,
            'hari_jatuh_tempo' => 20,
        ]);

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
    }

    public function test_cashier_cannot_manage_or_view_expenses(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/expenses')
            ->assertStatus(403);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/expenses', [])
            ->assertStatus(403);
    }

    public function test_supervisor_can_only_view_expenses(): void
    {
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/expenses')
            ->assertOk();

        $this->actingAs($this->supervisorUser, 'sanctum')
            ->postJson('/api/v1/expenses', [])
            ->assertStatus(403);
    }

    public function test_manager_and_above_can_create_expense_with_ledger_sync(): void
    {
        $payload = [
            'expense_category_uid' => $this->category->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 300000,
            'catatan' => 'Wifi Juni 2026',
            'tanggal' => '2026-06-19',
        ];

        // Create the expense
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/expenses', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('data.amount', 300000)
            ->assertJsonPath('data.nama', '190626#Wifi'); // Generated pattern: DDMMYY#CategoryName

        $expenseId = $response->json('data.uid');

        // Check cash account balance is decremented (1,000,000 - 300,000 = 700,000)
        $this->assertEquals(700000, $this->cashAccount->fresh()->saldo);

        // Verify credit entry is registered in CashLedger
        $this->assertDatabaseHas('cash_ledger', [
            'expense_uid' => $expenseId,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => -300000, // Negative for credit outflow
            'tipe' => 'credit',
            'kategori' => 'expense',
        ]);
    }

    public function test_validation_insufficient_balance(): void
    {
        // Try to log an expense of 1,200,000 (exceeds balance of 1,000,000)
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'expense_category_uid' => $this->category->uid,
                'cash_account_uid' => $this->cashAccount->uid,
                'amount' => 1200000,
                'tanggal' => '2026-06-19',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['cash_account_uid']);
    }

    public function test_update_expense_syncs_ledger(): void
    {
        $expense = Expense::create([
            'expense_category_uid' => $this->category->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 200000,
            'tanggal' => '2026-06-19',
            'user_uid' => $this->adminUser->uid,
        ]);

        $this->assertEquals(800000, $this->cashAccount->fresh()->saldo);

        // Update amount from 200,000 to 250,000
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->putJson("/api/v1/expenses/{$expense->uid}", [
                'amount' => 250000,
            ]);

        $response->assertOk();

        // New balance: 1,000,000 - 250,000 = 750,000
        $this->assertEquals(750000, $this->cashAccount->fresh()->saldo);

        // Ledger is updated
        $this->assertDatabaseHas('cash_ledger', [
            'expense_uid' => $expense->uid,
            'amount' => -250000,
        ]);
    }

    public function test_delete_expense_reverses_ledger(): void
    {
        $expense = Expense::create([
            'expense_category_uid' => $this->category->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 300000,
            'tanggal' => '2026-06-19',
            'user_uid' => $this->adminUser->uid,
        ]);

        $this->assertEquals(700000, $this->cashAccount->fresh()->saldo);

        // Delete/void expense
        $this->actingAs($this->managerUser, 'sanctum')
            ->deleteJson("/api/v1/expenses/{$expense->uid}")
            ->assertOk();

        // Balance restored back to 1,000,000
        $this->assertEquals(1000000, $this->cashAccount->fresh()->saldo);

        $this->assertDatabaseHas('cash_ledger', [
            'expense_uid' => $expense->uid,
            'amount' => 300000,
            'tipe' => 'inflow',
            'kategori' => 'expense_void'
        ]);
    }

    public function test_upcoming_dues_calculation(): void
    {
        // 1. Fetch upcoming: Wifi should show up since it hasn't been paid this month
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/expenses/upcoming-dues');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category_name', 'Wifi')
            ->assertJsonPath('data.0.hari_jatuh_tempo', 20);

        // 2. Pay the wifi bill for this month
        Expense::create([
            'expense_category_uid' => $this->category->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 300000,
            'tanggal' => Carbon::now()->toDateString(), // paid today
            'user_uid' => $this->adminUser->uid,
        ]);

        // 3. Fetch upcoming again: Wifi should no longer show up since it is paid
        $response = $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/expenses/upcoming-dues');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
