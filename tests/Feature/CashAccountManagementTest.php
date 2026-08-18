<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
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
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);

        // Setup test cash accounts
        $this->accountRegister = CashAccount::create([
            'uid' => 1,
            'nama' => 'Kas Kasir',
            'tipe' => 'register',
            'saldo' => 50000,
        ]);

        $this->accountVault = CashAccount::create([
            'uid' => 2,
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
    }

    public function test_manager_can_debit_cash_account(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/debit", [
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
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 20000,
            'tipe' => 'inflow',
            'kategori' => 'penyesuaian_saldo',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_uid' => $this->managerUser->uid,
            'action' => 'debit_cash_account',
            'model_type' => CashAccount::class,
            'model_uid' => $this->accountRegister->uid,
        ]);
    }

    public function test_manager_can_credit_cash_account(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountVault->uid}/credit", [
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
            'cash_account_uid' => $this->accountVault->uid,
            'amount' => -100000,
            'tipe' => 'outflow',
            'kategori' => 'biaya_operasional',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_uid' => $this->managerUser->uid,
            'action' => 'credit_cash_account',
            'model_type' => CashAccount::class,
            'model_uid' => $this->accountVault->uid,
        ]);
    }

    public function test_manager_cannot_credit_cash_account_exceeding_balance(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountVault->uid}/credit", [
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
                'from_account_uid' => $this->accountVault->uid,
                'to_account_uid' => $this->accountRegister->uid,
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
            'cash_account_uid' => $this->accountVault->uid,
            'amount' => -100000,
            'tipe' => 'transfer',
            'kategori' => 'transfer_manual',
        ]);

        // Verify inflow ledger entry
        $this->assertDatabaseHas('cash_ledger', [
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 100000,
            'tipe' => 'transfer',
            'kategori' => 'transfer_manual',
        ]);

        // Verify activity log
        $this->assertDatabaseHas('activity_logs', [
            'user_uid' => $this->managerUser->uid,
            'action' => 'transfer_cash',
            'model_type' => CashAccount::class,
            'model_uid' => $this->accountVault->uid,
        ]);
    }

    public function test_manager_cannot_transfer_exceeding_source_balance(): void
    {
        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->postJson('/api/v1/cash-accounts/transfer', [
                'from_account_uid' => $this->accountVault->uid,
                'to_account_uid' => $this->accountRegister->uid,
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
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/debit", ['amount' => 1000])
            ->assertStatus(403);

        // Try credit
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/credit", ['amount' => 1000])
            ->assertStatus(403);

        // Try transfer
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-accounts/transfer', [
                'from_account_uid' => $this->accountVault->uid,
                'to_account_uid' => $this->accountRegister->uid,
                'amount' => 1000,
            ])
            ->assertStatus(403);
    }

    public function test_unauthenticated_user_cannot_access_debit_credit_transfer(): void
    {
        // Try debit
        $this->postJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/debit", ['amount' => 1000])
            ->assertStatus(401);

        // Try credit
        $this->postJson("/api/v1/cash-accounts/{$this->accountRegister->uid}/credit", ['amount' => 1000])
            ->assertStatus(401);

        // Try transfer
        $this->postJson('/api/v1/cash-accounts/transfer', [
            'from_account_uid' => $this->accountVault->uid,
            'to_account_uid' => $this->accountRegister->uid,
            'amount' => 1000,
        ])
            ->assertStatus(401);
    }

    public function test_cash_flow_pagination_is_stable_with_identical_timestamps(): void
    {
        // Transfer mencatat 2 ledger dengan created_at identik dalam 1 transaksi.
        // Tanpa tiebreaker, urutan antar halaman tidak stabil → duplikat/terlewat.
        $now = now();
        foreach (range(1, 5) as $i) {
            CashLedger::create([
                'cash_account_uid' => $this->accountRegister->uid,
                'amount' => $i,
                'tipe' => 'inflow',
                'kategori' => 'test',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $page1 = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?per_page=2&page=1')
            ->assertOk()
            ->json('data');
        $page2 = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?per_page=2&page=2')
            ->assertOk()
            ->json('data');

        $uids1 = collect($page1)->pluck('uid')->all();
        $uids2 = collect($page2)->pluck('uid')->all();

        $this->assertCount(2, $uids1);
        $this->assertCount(2, $uids2);
        $this->assertEmpty(array_intersect($uids1, $uids2), 'Tidak boleh ada item duplikat antar halaman.');
    }

    public function test_cash_flow_filters_by_date_range(): void
    {
        $old = CashLedger::create([
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 100,
            'tipe' => 'inflow',
            'kategori' => 'lama',
        ]);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();

        $new = CashLedger::create([
            'cash_account_uid' => $this->accountRegister->uid,
            'amount' => 200,
            'tipe' => 'inflow',
            'kategori' => 'baru',
        ]);
        $new->forceFill(['created_at' => now()])->save();

        $response = $this->actingAs($this->managerUser, 'sanctum')
            ->getJson('/api/v1/cash-flow?from=' . now()->subDays(1)->format('Y-m-d') . '&to=' . now()->format('Y-m-d'))
            ->assertOk();

        $kategoris = collect($response->json('data'))->pluck('kategori')->all();
        $this->assertContains('baru', $kategoris);
        $this->assertNotContains('lama', $kategoris);
    }
}
