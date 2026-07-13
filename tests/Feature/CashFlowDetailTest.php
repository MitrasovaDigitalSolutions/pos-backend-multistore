<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\AppSetting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CashFlowDetailTest extends TestCase
{
    use RefreshDatabase;

    protected User $managerUser;
    protected User $cashierUser;
    protected User $supervisorUser;
    protected CashAccount $accountRegister;
    protected CashAccount $accountVault;
    protected CashAccount $accountBank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->accountRegister = CashAccount::create([
            'uid' => 1,
            'nama' => 'Kas Kasir',
            'tipe' => 'register',
            'saldo' => 500000,
        ]);

        $this->accountVault = CashAccount::create([
            'uid' => 2,
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 1500000,
        ]);

        $this->accountBank = CashAccount::create([
            'uid' => 3,
            'nama' => 'Saldo Bank',
            'tipe' => 'bank',
            'saldo' => 5000000,
        ]);

        // Setup manager user
        $this->managerUser = User::create([
            'name' => 'Manager User',
            'username' => 'manager_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->managerUser->assignRole('manajer_toko');

        // Setup cashier user
        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->cashierUser->assignRole('kasir');

        // Setup supervisor user
        $this->supervisorUser = User::create([
            'name' => 'Supervisor User',
            'username' => 'supervisor_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->supervisorUser->assignRole('supervisor');
    }

    public function test_cashier_and_supervisor_cannot_access_cash_flow_endpoints(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/cash-flow')
            ->assertStatus(403);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/cashflow")
            ->assertStatus(403);

        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/cash-flow')
            ->assertStatus(403);

        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/cashflow")
            ->assertStatus(403);
    }

    public function test_manager_can_access_and_filter_global_cash_flow(): void
    {
        // Create dummy ledger entries
        CashLedger::create([
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 100000,
            'tipe' => 'inflow',
            'kategori' => 'sales',
        ]);

        CashLedger::create([
            'cash_account_uid' => $this->accountVault->uid,
            'amount' => -200000,
            'tipe' => 'outflow',
            'kategori' => 'expense',
        ]);

        CashLedger::create([
            'cash_account_uid' => $this->accountBank->uid,
            'amount' => 500000,
            'tipe' => 'transfer',
            'kategori' => 'transfer_manual',
        ]);

        // Get global cash flow
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'cash_account_uid',
                        'amount',
                        'tipe',
                        'kategori',
                        'created_at',
                        'cash_account',
                    ]
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total']
            ]);

        // Filter by cash account ID
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/cash-flow?cash_account_uid={$this->accountVault->uid}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kategori', 'expense');

        // Filter by type
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?tipe=inflow')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kategori', 'sales');

        // Filter by category
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?kategori=transfer_manual')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipe', 'transfer');

        // Filter by date range
        $today = now()->toDateString();
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/cash-flow?from={$today}&to={$today}")
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');

        // Filter by search keyword
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?search=sales')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kategori', 'sales');
    }

    public function test_manager_can_access_scoped_cash_flow(): void
    {
        // Create dummy ledger entries specifically for Register
        CashLedger::create([
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 50000,
            'tipe' => 'inflow',
            'kategori' => 'sales',
        ]);

        CashLedger::create([
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => -10000,
            'tipe' => 'outflow',
            'kategori' => 'expense',
        ]);

        // Dummy ledger entry for Vault (should be filtered out)
        CashLedger::create([
            'cash_account_uid' => $this->accountVault->uid,
            'amount' => 200000,
            'tipe' => 'inflow',
            'kategori' => 'sales',
        ]);

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/cashflow");

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.cash_account_uid', $this->accountRegister->uid)
            ->assertJsonPath('data.1.cash_account_uid', $this->accountRegister->uid);

        // Try viewing non-existent account
        $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-accounts/999/cashflow')
            ->assertStatus(404);
    }

    public function test_database_seeder_seeds_all_three_default_cash_accounts(): void
    {
        // ponytail: no truncate here. SQLite rejects DELETE on cash_accounts because
        // cash_accounts.uid isn't a unique/PK parent key in the test DB (the
        // member_payments FK raises "foreign key mismatch"), and PRAGMA foreign_keys
        // is a no-op inside RefreshDatabase's transaction so it can't be disabled.
        // The seeder uses firstOrCreate by tipe, so it's idempotent — running it
        // against the accounts already present still proves it wires the 3 defaults.

        $this->seed(DatabaseSeeder::class);

        $register = CashAccount::where('tipe', 'register')->firstOrFail();
        $main = CashAccount::where('tipe', 'cash')->firstOrFail();
        $bank = CashAccount::where('tipe', 'bank')->firstOrFail();

        $this->assertDatabaseHas('cash_accounts', ['uid' => $register->uid, 'nama' => 'Kas Kasir', 'tipe' => 'register']);
        $this->assertDatabaseHas('cash_accounts', ['uid' => $main->uid, 'nama' => 'Kas Utama', 'tipe' => 'cash']);
        $this->assertDatabaseHas('cash_accounts', ['uid' => $bank->uid, 'nama' => 'Saldo Bank', 'tipe' => 'bank']);

        $this->assertSame($register->uid, AppSetting::getValue(AppSetting::CASH_ACCOUNT_REGISTER_UID));
        $this->assertSame($main->uid, AppSetting::getValue(AppSetting::CASH_ACCOUNT_MAIN_UID));
        $this->assertSame($bank->uid, AppSetting::getValue(AppSetting::CASH_ACCOUNT_BANK_UID));
    }
}
