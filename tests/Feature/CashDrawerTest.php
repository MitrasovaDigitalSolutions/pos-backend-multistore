<?php

namespace Tests\Feature;

use App\Models\CashDrawerSession;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashDrawerTest extends TestCase
{
    use RefreshDatabase;

    protected User $cashierUser;
    protected User $otherCashierUser;
    protected User $supervisorUser;
    protected User $managerUser;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 10000000]);

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->cashierUser->assignRole('kasir');

        $this->otherCashierUser = User::create([
            'name' => 'Other Cashier',
            'username' => 'other_cashier',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->otherCashierUser->assignRole('kasir');

        $this->supervisorUser = User::create([
            'name' => 'Supervisor User',
            'username' => 'supervisor_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->managerUser = User::create([
            'name' => 'Manager User',
            'username' => 'manager_user',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => 1,
        ]);
        $this->managerUser->assignRole('manajer_toko');

        $this->product = Product::create([
            'nama' => 'Aqua 600ml',
            'merek' => 'Danone',
            'barcode' => '8990001002',
            'stok' => 50,
            'harga' => 10000,
            'status' => 'active',
        ]);
    }

    public function test_cashier_can_open_adjust_and_close_cash_drawer(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 100000,
                'opening_note' => 'Modal awal shift pagi.',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.opening_balance', 100000)
            ->assertJsonPath('data.expected_cash', 100000);

        $sessionId = $response->json('data.uid');

        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/cash-drawer/current')
            ->assertOk()
            ->assertJsonPath('data.uid', $sessionId);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-in", [
                'amount' => 20000,
                'note' => 'Tambahan uang kecil.',
            ])
            ->assertOk()
            ->assertJsonPath('data.expected_cash', 120000)
            ->assertJsonPath('data.cash_in_total', 20000);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-out", [
                'amount' => 15000,
                'note' => 'Pembelian lakban.',
            ])
            ->assertOk()
            ->assertJsonPath('data.expected_cash', 105000)
            ->assertJsonPath('data.cash_out_total', 15000);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/close", [
                'actual_closing_balance' => 104000,
                'closing_note' => 'Selisih kurang seribu.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.actual_closing_balance', 104000)
            ->assertJsonPath('data.difference', -1000);

        $this->assertDatabaseHas('cash_drawer_movements', [
            'cash_drawer_session_uid' => $sessionId,
            'type' => 'opening',
            'amount' => 100000,
        ]);

        $this->assertDatabaseHas('cash_drawer_movements', [
            'cash_drawer_session_uid' => $sessionId,
            'type' => 'close',
            'balance_before' => 105000,
            'balance_after' => 104000,
        ]);
    }

    /**
     * C2: Closing a drawer must record which user closed it in closed_by_uid.
     */
    public function test_closing_drawer_records_closing_user(): void
    {
        $openResponse = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 100000,
            ]);

        $sessionId = $openResponse->json('data.uid');

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/close", [
                'actual_closing_balance' => 100000,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->assertDatabaseHas('cash_drawer_sessions', [
            'uid' => $sessionId,
            'closed_by_uid' => $this->cashierUser->uid,
        ]);
    }

    public function test_cashier_cannot_open_second_active_cash_drawer(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 50000,
            ])
            ->assertCreated();

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 25000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cash_drawer');
    }

    public function test_cash_payment_is_recorded_to_active_cash_drawer(): void
    {
        $openResponse = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 50000,
            ]);

        $sessionId = $openResponse->json('data.uid');

        $transactionResponse = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 50000,
                'items' => [
                    ['product_uid' => $this->product->uid, 'quantity' => 2],
                ],
            ]);

        $transactionResponse->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'cash')
            ->assertJsonPath('data.cash_drawer_session_uid', $sessionId);

        $transactionId = $transactionResponse->json('data.uid');

        $this->assertDatabaseHas('cash_drawer_sessions', [
            'uid' => $sessionId,
            'expected_cash' => 70000,
            'cash_sales_total' => 20000,
        ]);

        $this->assertDatabaseHas('cash_drawer_movements', [
            'cash_drawer_session_uid' => $sessionId,
            'type' => 'cash_sale',
            'amount' => 20000,
            'reference_uid' => $transactionId,
            'reference_type' => 'sale',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'cash_drawer_cash_sale',
            'model_type' => CashDrawerSession::class,
            'model_uid' => $sessionId,
        ]);
    }

    // H7: cash that enters the physical drawer must also enter the register
    // account ledger, so each session reconciles -- even with overlapping cashiers.
    public function test_overlapping_sessions_register_ledger_matches_expected_cash(): void
    {
        $member = \App\Models\Member::create([
            'kode' => 'M-H7',
            'nama' => 'Member Hutang',
            'status' => 'active',
            'hutang' => 0,
        ]);

        $register = \App\Models\CashAccount::where('tipe', 'register')->first();

        // --- Cashier A opens ---
        $sessA = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', ['opening_balance' => 100000])
            ->json('data.uid');

        // --- Cashier B opens (overlapping) ---
        $sessB = $this->actingAs($this->otherCashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', ['opening_balance' => 50000])
            ->json('data.uid');

        // A: cash sale (2 x 10000 = 20000)
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 20000,
                'items' => [['product_uid' => $this->product->uid, 'quantity' => 2]],
            ])->assertCreated();

        // A: debt sale with cash DP. total = 3 x 10000 = 30000, DP = 10000, debt = 20000
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'debt',
                'member_uid' => $member->uid,
                'cash_received' => 10000,
                'debt_details' => ['cash_received' => 10000, 'debt_amount' => 20000],
                'items' => [['product_uid' => $this->product->uid, 'quantity' => 3]],
            ])->assertCreated();

        // B: cash sale (1 x 10000) + cash-in 5000 + cash-out 3000
        $this->actingAs($this->otherCashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 10000,
                'items' => [['product_uid' => $this->product->uid, 'quantity' => 1]],
            ])->assertCreated();
        $this->actingAs($this->otherCashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessB}/cash-in", ['amount' => 5000, 'note' => 'tambah'])
            ->assertOk();
        $this->actingAs($this->otherCashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessB}/cash-out", ['amount' => 3000, 'note' => 'beli'])
            ->assertOk();

        // For each session, the register-account ledger rows tagged to that session
        // (excluding the close sweep/shortage/overage) must equal expected_cash.
        foreach ([$sessA, $sessB] as $sessUid) {
            $session = \App\Models\CashDrawerSession::find($sessUid);
            $ledgerSum = \App\Models\CashLedger::where('cash_drawer_session_uid', $sessUid)
                ->where('cash_account_uid', $register->uid)
                ->whereNotIn('kategori', ['cash_drawer_close', 'shortage', 'overage'])
                ->sum('amount');

            $this->assertEquals(
                $session->expected_cash,
                $ledgerSum,
                "Register ledger for session {$sessUid} should equal expected_cash"
            );
        }

        // Close both sessions exactly (no shortage/overage).
        $sessionA = \App\Models\CashDrawerSession::find($sessA);
        $sessionB = \App\Models\CashDrawerSession::find($sessB);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessA}/close", [
                'actual_closing_balance' => $sessionA->expected_cash,
            ])->assertOk();
        $this->actingAs($this->otherCashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessB}/close", [
                'actual_closing_balance' => $sessionB->expected_cash,
            ])->assertOk();

        // After both close with no discrepancy, every session nets to 0 in the
        // register account, so the register balance returns to 0.
        $this->assertEquals(0, $register->fresh()->saldo);
    }

    public function test_cashier_cannot_operate_other_cashiers_drawer(): void
    {
        $session = CashDrawerSession::create([
            'store_uid' => 1,
            'user_uid' => $this->otherCashierUser->uid,
            'opening_balance' => 30000,
            'expected_cash' => 30000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$session->uid}/cash-in", [
                'amount' => 10000,
                'note' => 'Tidak boleh.',
            ])
            ->assertForbidden();

        $this->actingAs($this->managerUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$session->uid}/cash-in", [
                'amount' => 10000,
                'note' => 'Supervisor menambah kas.',
            ])
            ->assertOk()
            ->assertJsonPath('data.expected_cash', 40000);
    }

    public function test_cash_out_creates_expense_and_ledgers(): void
    {
        $openResponse = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 100000,
            ]);
        $sessionId = $openResponse->json('data.uid');
        $registerAccountUid = \App\Models\CashAccount::where('tipe', 'register')->first()->uid;

        // Case 1: Cash out without category (falls back to default)
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-out", [
                'amount' => 15000,
                'note' => 'Beli lakban',
            ])
            ->assertOk();

        // Assert Expense was created
        $this->assertDatabaseHas('expense_categories', [
            'nama' => 'Pengeluaran Kasir',
        ]);
        $defaultCategory = \App\Models\ExpenseCategory::where('nama', 'Pengeluaran Kasir')->first();
        $this->assertNotNull($defaultCategory);

        $this->assertDatabaseHas('expenses', [
            'expense_category_uid' => $defaultCategory->uid,
            'cash_account_uid' => $registerAccountUid,
            'amount' => 15000,
            'nama' => 'Beli lakban',
            'catatan' => 'Beli lakban',
        ]);

        $expense = \App\Models\Expense::where('expense_category_uid', $defaultCategory->uid)->first();
        $this->assertNotNull($expense);

        // Assert CashLedger was created, associated with Expense and Cash Drawer
        $this->assertDatabaseHas('cash_ledger', [
            'expense_uid' => $expense->uid,
            'cash_account_uid' => $registerAccountUid,
            'amount' => -15000,
            'kategori' => 'cash_out',
            'cash_drawer_session_uid' => $sessionId,
        ]);

        // Case 2: Cash out with explicit category
        $customCategory = \App\Models\ExpenseCategory::create([
            'nama' => 'Kategori Lain',
            'keterangan' => 'Pengujian',
        ]);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-out", [
                'amount' => 10000,
                'note' => 'Beli pulpen',
                'expense_category_uid' => $customCategory->uid,
            ])
            ->assertOk();

        $this->assertDatabaseHas('expenses', [
            'expense_category_uid' => $customCategory->uid,
            'amount' => 10000,
            'nama' => 'Beli pulpen',
            'catatan' => 'Beli pulpen',
        ]);
    }

    public function test_cash_in_out_blocked_when_setting_false(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko 1', 'is_active' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->cashierUser->stores()->attach($store->uid);
        $this->cashierUser->update(['store_uid' => $store->uid]);

        // BelongsToStore creating hook fills store_uid from StoreContext
        \App\Models\CashAccount::create(['nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 10000000]);

        $open = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 100000,
                'opening_note' => 'Modal shift.',
            ])
            ->assertCreated();
        $sessionId = $open->json('data.uid');

        AppSetting::withoutGlobalScope('store')->updateOrCreate(
            ['key' => AppSetting::CASH_IN_OUT_ENABLED, 'store_uid' => null],
            ['value' => 'false']
        );

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-in", [
                'amount' => 20000,
                'note' => 'Tambahan uang.',
            ])
            ->assertStatus(403);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-out", [
                'amount' => 15000,
                'note' => 'Pembelian lakban.',
            ])
            ->assertStatus(403);

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }

    public function test_cash_in_out_allowed_when_setting_true(): void
    {
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko 1', 'is_active' => true]);
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->cashierUser->stores()->attach($store->uid);
        $this->cashierUser->update(['store_uid' => $store->uid]);

        // BelongsToStore creating hook fills store_uid from StoreContext
        \App\Models\CashAccount::create(['nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 10000000]);

        $open = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/cash-drawer/open', [
                'opening_balance' => 100000,
                'opening_note' => 'Modal shift.',
            ])
            ->assertCreated();
        $sessionId = $open->json('data.uid');

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson("/api/v1/cash-drawer/sessions/{$sessionId}/cash-in", [
                'amount' => 20000,
                'note' => 'Tambahan uang.',
            ])
            ->assertOk();

        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
    }
}
