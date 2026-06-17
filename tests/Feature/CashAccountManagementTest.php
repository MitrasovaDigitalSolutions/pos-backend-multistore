<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CashAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $managerUser;
    protected User $cashierUser;
    protected CashAccount $accountRegister;
    protected CashAccount $accountVault;

    protected function setUp(): void
    {
        parent::setUp();

        // Seed roles and permissions
        $this->seed(RolePermissionSeeder::class);

        // Setup test cash accounts
        $this->accountRegister = CashAccount::create([
            'id' => 1,
            'nama' => 'Kas Kasir',
            'tipe' => 'register',
            'saldo' => 50000,
        ]);

        $this->accountVault = CashAccount::create([
            'id' => 2,
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 500000,
        ]);

        // Setup manager user
        $this->managerUser = User::create([
            'name' => 'Manager User',
            'username' => 'manager_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_id' => 1,
        ]);
        $this->managerUser->assignRole('manajer_toko');

        // Setup cashier user
        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_id' => 1,
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_manager_can_debit_cash_account(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->id}/debit", [
                'amount' => 20000,
                'kategori' => 'penyesuaian_saldo',
                'catatan' => 'Debit manual uji coba.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.saldo', 70000);

        // Verify balance in DB
        $this->assertEquals(70000, $this->accountRegister->fresh()->saldo);

        // Verify ledger entry
        $this->assertDatabaseHas('cash_ledger', [
            'cash_account_id' => $this->accountRegister->id,
            'amount' => 20000,
            'tipe' => 'inflow',
            'kategori' => 'penyesuaian_saldo',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->managerUser->id,
            'action' => 'debit_cash_account',
            'model_type' => CashAccount::class,
            'model_id' => $this->accountRegister->id,
        ]);
    }

    public function test_manager_can_credit_cash_account(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountVault->id}/credit", [
                'amount' => 100000,
                'kategori' => 'biaya_operasional',
                'catatan' => 'Kredit manual uji coba.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.saldo', 400000);

        // Verify balance in DB
        $this->assertEquals(400000, $this->accountVault->fresh()->saldo);

        // Verify ledger entry
        $this->assertDatabaseHas('cash_ledger', [
            'cash_account_id' => $this->accountVault->id,
            'amount' => -100000,
            'tipe' => 'outflow',
            'kategori' => 'biaya_operasional',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->managerUser->id,
            'action' => 'credit_cash_account',
            'model_type' => CashAccount::class,
            'model_id' => $this->accountVault->id,
        ]);
    }

    public function test_manager_cannot_credit_cash_account_exceeding_balance(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountVault->id}/credit", [
                'amount' => 600000,
                'catatan' => 'Melebihi saldo.',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        // Verify balance is unchanged
        $this->assertEquals(500000, $this->accountVault->fresh()->saldo);
    }

    public function test_manager_can_transfer_between_cash_accounts(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/cash-accounts/transfer', [
                'from_account_id' => $this->accountVault->id,
                'to_account_id' => $this->accountRegister->id,
                'amount' => 100000,
                'catatan' => 'Transfer dari brankas ke kasir.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.from_account.saldo', 400000)
            ->assertJsonPath('data.to_account.saldo', 150000);

        // Verify balances in DB
        $this->assertEquals(400000, $this->accountVault->fresh()->saldo);
        $this->assertEquals(150000, $this->accountRegister->fresh()->saldo);

        // Verify outflow ledger entry
        $this->assertDatabaseHas('cash_ledger', [
            'cash_account_id' => $this->accountVault->id,
            'amount' => -100000,
            'tipe' => 'transfer',
            'kategori' => 'transfer_manual',
        ]);

        // Verify inflow ledger entry
        $this->assertDatabaseHas('cash_ledger', [
            'cash_account_id' => $this->accountRegister->id,
            'amount' => 100000,
            'tipe' => 'transfer',
            'kategori' => 'transfer_manual',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->managerUser->id,
            'action' => 'transfer_cash',
            'model_type' => CashAccount::class,
            'model_id' => $this->accountVault->id,
        ]);
    }

    public function test_manager_cannot_transfer_exceeding_source_balance(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/cash-accounts/transfer', [
                'from_account_id' => $this->accountVault->id,
                'to_account_id' => $this->accountRegister->id,
                'amount' => 600000,
                'catatan' => 'Transfer melebihi saldo.',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        // Verify balances are unchanged
        $this->assertEquals(500000, $this->accountVault->fresh()->saldo);
        $this->assertEquals(50000, $this->accountRegister->fresh()->saldo);
    }

    public function test_cashier_cannot_access_debit_credit_transfer(): void
    {
        // Try debit
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->id}/debit", ['amount' => 1000])
            ->assertStatus(403);

        // Try credit
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->id}/credit", ['amount' => 1000])
            ->assertStatus(403);

        // Try transfer
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-accounts/transfer', [
                'from_account_id' => $this->accountVault->id,
                'to_account_id' => $this->accountRegister->id,
                'amount' => 1000,
            ])
            ->assertStatus(403);
    }

    public function test_unauthenticated_user_cannot_access_debit_credit_transfer(): void
    {
        // Try debit
        $this->postJson("/api/v1/cash-accounts/{$this->accountRegister->id}/debit", ['amount' => 1000])
            ->assertStatus(401);

        // Try credit
        $this->postJson("/api/v1/cash-accounts/{$this->accountRegister->id}/credit", ['amount' => 1000])
            ->assertStatus(401);

        // Try transfer
        $this->postJson('/api/v1/cash-accounts/transfer', [
            'from_account_id' => $this->accountVault->id,
            'to_account_id' => $this->accountRegister->id,
            'amount' => 1000,
        ])
            ->assertStatus(401);
    }
}
