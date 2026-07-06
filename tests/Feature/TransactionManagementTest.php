<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\Member;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TransactionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $supervisorUser;
    protected User $cashierUser;
    protected User $otherCashierUser;
    protected Product $product1;
    protected Product $product2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        \App\Models\CashAccount::create(['uid' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 0]);
        \App\Models\CashAccount::create(['uid' => 2, 'nama' => 'Kas Utama', 'tipe' => 'cash', 'saldo' => 0]);
        $bankAcc = \App\Models\CashAccount::create(['uid' => 3, 'nama' => 'Kas Bank', 'tipe' => 'bank', 'saldo' => 0]);
        
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID, 'value' => 1]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID, 'value' => 2]);
        \App\Models\AppSetting::create(['key' => \App\Models\AppSetting::CASH_ACCOUNT_BANK_UID, 'value' => 3]);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_user',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->supervisorUser = User::create([
            'name' => 'Supervisor User',
            'username' => 'spv_user',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_user',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');

        $this->otherCashierUser = User::create([
            'name' => 'Other Cashier',
            'username' => 'other_cashier',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->otherCashierUser->assignRole('kasir');

        $this->product1 = Product::create([
            'nama' => 'Aqua 600ml',
            'merek' => 'Danone',
            'barcode' => '8990001002',
            'stok' => 50,
            'harga' => 3000,
            'status' => 'active',
        ]);

        $this->product2 = Product::create([
            'nama' => 'Pringles 110g',
            'merek' => 'Kellogg',
            'barcode' => '8990001003',
            'stok' => 10,
            'harga' => 22000,
            'status' => 'active',
        ]);
    }

    public function test_cashier_can_checkout_bulk_cash(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 50000,
                'diskon' => 1000,
                'pajak' => 500,
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 5], // 15000
                    ['barcode' => '8990001003', 'quantity' => 1], // 22000
                ], // total = 37000 - 1000 + 500 = 36500
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'cash')
            ->assertJsonPath('data.subtotal', 37000)
            ->assertJsonPath('data.total', 36500)
            ->assertJsonPath('data.nominal_bayar', 50000)
            ->assertJsonPath('data.kembalian', 13500);

        $this->assertEquals(45, $this->product1->fresh()->stok);
        $this->assertEquals(9, $this->product2->fresh()->stok);

        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product1->uid,
            'tipe' => 'sale',
            'kuantitas' => -5,
            'stok_sebelum' => 50,
            'stok_sesudah' => 45,
            'referensi_tipe' => 'sale',
        ]);
    }

    public function test_cashier_cannot_checkout_cash_insufficient_payment(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 10000,
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 5], // 15000
                ],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['cash_received']);

        $this->assertEquals(50, $this->product1->fresh()->stok);
    }

    public function test_cashier_can_checkout_bulk_card(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'card',
                'jenis_kartu' => 'credit',
                'nomor_kartu_akhir' => '4321',
                'referensi_edc' => 'EDC-998877',
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 2], // 44000
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'card')
            ->assertJsonPath('data.total', 44000)
            ->assertJsonPath('data.jenis_kartu', 'kredit') // credit maps to kredit
            ->assertJsonPath('data.nomor_kartu_akhir', '4321')
            ->assertJsonPath('data.referensi_edc', 'EDC-998877');

        $this->assertEquals(8, $this->product2->fresh()->stok);
    }

    public function test_cashier_can_checkout_bulk_split(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'split',
                'cash_amount' => 10000,
                'card_amount' => 15000,
                'nominal_bayar' => 20000, // cash received for cash portion
                'jenis_kartu' => 'debit',
                'nomor_kartu_akhir' => '5678',
                'referensi_edc' => 'EDC-665544',
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 1], // 22000
                    ['product_uid' => $this->product1->uid, 'quantity' => 1], // 3000
                ], // total = 25000
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'split')
            ->assertJsonPath('data.total', 25000)
            ->assertJsonPath('data.nominal_bayar', 35000) // nominal_bayar + card_amount = 20000 + 15000
            ->assertJsonPath('data.kembalian', 10000) // nominal_bayar - cash_amount = 20000 - 10000
            ->assertJsonPath('data.jenis_kartu', 'debit')
            ->assertJsonPath('data.nomor_kartu_akhir', '5678')
            ->assertJsonPath('data.referensi_edc', 'EDC-665544');

        $this->assertEquals(9, $this->product2->fresh()->stok);
        $this->assertEquals(49, $this->product1->fresh()->stok);
    }

    public function test_checkout_rejects_insufficient_stock(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 300000,
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 11], // only 10 in stock
                ],
            ]);

        $response->assertUnprocessable();
        $this->assertEquals(10, $this->product2->fresh()->stok);
    }

    public function test_get_sale_detail(): void
    {
        // 1. Create a completed sale
        $trx = Sale::create([
            'store_uid' => 1,
            'user_uid' => $this->cashierUser->uid,
            'nomor_transaksi' => 'TRX-TEST-DETAIL',
            'status' => 'completed',
            'subtotal' => 3000,
            'total' => 3000,
            'metode_pembayaran' => 'cash',
        ]);
        $trx->items()->create([
            'product_uid' => $this->product1->uid,
            'nama_produk' => $this->product1->nama,
            'harga_satuan' => 3000,
            'kuantitas' => 1,
            'subtotal' => 3000,
        ]);

        // 2. Fetch detail
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/transactions/{$trx->uid}");

        $response->assertOk()
            ->assertJsonPath('data.nomor_transaksi', 'TRX-TEST-DETAIL')
            ->assertJsonPath('data.items.0.nama_produk', 'Aqua 600ml');
    }

    public function test_kasir_can_only_see_their_own_transactions_in_history(): void
    {
        // Cashier 1 transaction
        Sale::create([
            'store_uid' => 1,
            'user_uid' => $this->cashierUser->uid,
            'nomor_transaksi' => 'TRX-CASHIER-1',
            'status' => 'completed',
            'subtotal' => 3000,
            'total' => 3000,
            'metode_pembayaran' => 'cash',
        ]);

        // Cashier 2 transaction
        Sale::create([
            'store_uid' => 1,
            'user_uid' => $this->otherCashierUser->uid,
            'nomor_transaksi' => 'TRX-CASHIER-2',
            'status' => 'completed',
            'subtotal' => 3000,
            'total' => 3000,
            'metode_pembayaran' => 'cash',
        ]);

        // Cashier 1 checks history (should only see their own)
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.nomor_transaksi', 'TRX-CASHIER-1');

        // Supervisor checks history (should see both)
        $this->actingAs($this->supervisorUser, 'sanctum')
            ->getJson('/api/v1/transactions')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_reports_api_endpoints(): void
    {
        // 1. Complete one cash sale (Aqua * 3 = 9000) via unified checkout
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 10000,
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 3],
                ],
            ])->assertCreated();

        // 2. Complete one card sale (Pringles * 1 = 22000) via unified checkout
        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'card',
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 1],
                ],
            ])->assertCreated();

        // 3. Call /reports/summary
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/summary')
            ->assertOk()
            ->assertJsonPath('data.sales_count', 2)
            ->assertJsonPath('data.items_sold', 4)
            ->assertJsonPath('data.net_sales', 31000);
    }

    public function test_cashier_can_checkout_bulk_nested_cash(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_details' => [
                    'cash_received' => 50000,
                ],
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 5],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'cash')
            ->assertJsonPath('data.nominal_bayar', 50000)
            ->assertJsonPath('data.kembalian', 35000);
    }

    public function test_cashier_can_checkout_bulk_nested_card(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'card',
                'card_details' => [
                    'jenis_kartu' => 'credit',
                    'nomor_kartu_akhir' => '4321',
                    'referensi_edc' => 'EDC-998877',
                ],
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 2],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'card')
            ->assertJsonPath('data.jenis_kartu', 'kredit')
            ->assertJsonPath('data.nomor_kartu_akhir', '4321')
            ->assertJsonPath('data.referensi_edc', 'EDC-998877');
    }

    public function test_cashier_can_checkout_bulk_nested_split(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'split',
                'split_details' => [
                    'cash_amount' => 10000,
                    'card_amount' => 15000,
                    'nominal_bayar' => 20000,
                    'jenis_kartu' => 'debit',
                    'nomor_kartu_akhir' => '5678',
                    'referensi_edc' => 'EDC-665544',
                ],
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 1],
                    ['product_uid' => $this->product1->uid, 'quantity' => 1],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.metode_pembayaran', 'split')
            ->assertJsonPath('data.total', 25000)
            ->assertJsonPath('data.nominal_bayar', 35000)
            ->assertJsonPath('data.kembalian', 10000);
    }

    /**
     * C4: A discount greater than the server-computed subtotal must be rejected (422),
     * preventing a tampered client from driving the total to zero.
     */
    public function test_checkout_rejects_discount_greater_than_subtotal(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 0,
                'diskon' => 999999, // subtotal is only 3000
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 1], // 3000
                ],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['diskon']);

        // Stock must NOT have been deducted on a rejected sale.
        $this->assertEquals(50, $this->product1->fresh()->stok);
        $this->assertDatabaseMissing('sales', ['status' => 'completed']);
    }

    public function test_checkout_allows_discount_equal_to_subtotal(): void
    {
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 0,
                'diskon' => 3000, // exactly the subtotal
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 1], // 3000
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.total', 0)
            ->assertJsonPath('data.diskon', 3000);
    }

    /**
     * C5: The debt amount must be computed by the server as (total - cash_received),
     * ignoring any client-supplied debt_amount, so member.hutang cannot be tampered.
     */
    public function test_debt_sale_uses_server_computed_debt_amount(): void
    {
        $member = Member::create([
            'kode' => 'M-001',
            'nama' => 'Budi',
            'status' => 'active',
            'hutang' => 0,
        ]);

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'debt',
                'member_uid' => $member->uid,
                'cash_received' => 10000,
                'debt_details' => [
                    'cash_received' => 10000,
                    'debt_amount' => 1, // bogus client value, must be ignored
                ],
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 2], // 44000
                ],
            ]);

        // total = 44000, cash = 10000 -> debt must be 34000 (not the bogus 1)
        $response->assertCreated()
            ->assertJsonPath('data.total', 44000)
            ->assertJsonPath('data.debt_amount', 34000);

        $this->assertEquals(34000, $member->fresh()->hutang);
    }

    /**
     * C3: The debt-history endpoint must query the correct member_uid column.
     */
    public function test_debt_history_returns_member_debt_sales(): void
    {
        $member = Member::create([
            'kode' => 'M-002',
            'nama' => 'Siti',
            'status' => 'active',
            'hutang' => 0,
        ]);

        $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'debt',
                'member_uid' => $member->uid,
                'cash_received' => 0,
                'items' => [
                    ['product_uid' => $this->product1->uid, 'quantity' => 1], // 3000
                ],
            ])->assertCreated();

        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson("/api/v1/members/debt-history/{$member->uid}")
            ->assertOk()
            ->assertJsonPath('data.debt_transactions.total', 1);
    }

    /**
     * C1: Voiding a completed cash sale must reverse the register balance and
     * restore product stock.
     */
    public function test_voiding_sale_reverses_balance_and_restores_stock(): void
    {
        // Start a cash drawer session to satisfy cash out logic
        $session = \App\Models\CashDrawerSession::create([
            'store_id' => 1,
            'user_id' => $this->cashierUser->id,
            'user_uid' => $this->cashierUser->uid,
            'opening_balance' => 0,
            'expected_cash' => 0,
            'cash_sales_total' => 0,
            'status' => 'open',
            'opened_at' => now(),
            'uid' => \Illuminate\Support\Str::uuid(),
            'store_uid' => \Illuminate\Support\Str::uuid()
        ]);
        
        // Complete a cash sale (2 x Pringles = 44000)
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'cash',
                'cash_received' => 44000,
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 2],
                ],
            ])->assertCreated();

        $saleUid = $response->json('data.uid');
        $registerAccount = CashAccount::where('tipe', 'register')->first();

        $this->assertEquals(8, $this->product2->fresh()->stok);
        $this->assertEquals(44000, $registerAccount->fresh()->saldo);

        $sale = Sale::where('uid', $saleUid)->first();

        // Need to set cash_drawer_session_uid since the checkout doesn't mock the drawer session fetching perfectly
        $sale->update(['cash_drawer_session_uid' => $session->uid]);
        $session->update(['expected_cash' => 44000, 'cash_sales_total' => 44000]);

        // Void the sale
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/transactions/{$sale->uid}/void", [
                'void_reason' => 'Customer changed mind',
            ])->assertOk();

        $sale->refresh();
        $this->assertEquals('void', $sale->status);
        $this->assertEquals('Customer changed mind', $sale->catatan_void);
        $this->assertEquals($this->adminUser->uid, $sale->void_by_uid);
        $this->assertNotNull($sale->voided_at);

        // Stock restored and register balance reversed.
        $this->assertEquals(10, $this->product2->fresh()->stok);
        $this->assertEquals(0, $registerAccount->fresh()->saldo);

        // Ledger rows for the sale are now reversal entries instead of missing
        $this->assertEquals(2, CashLedger::where('sale_uid', $saleUid)->count());
        $this->assertDatabaseHas('cash_ledger', [
            'sale_uid' => $saleUid,
            'amount' => -44000,
            'tipe' => 'outflow', // Because it was inflow originally
        ]);

        // A compensating stock movement was recorded.
        $this->assertDatabaseHas('stock_movements', [
            'product_uid' => $this->product2->uid,
            'tipe' => 'sale_void',
            'kuantitas' => 2,
            'referensi_uid' => $saleUid,
        ]);
        
        $session->refresh();
        $this->assertEquals(0, $session->expected_cash);
        $this->assertEquals(0, $session->cash_sales_total);
    }
    
    public function test_voiding_sale_cross_session_redirects_to_main_account_and_skips_drawer(): void
    {
        // 1. Create a closed cash drawer session from the past
        $pastSession = \App\Models\CashDrawerSession::create([
            'store_id' => 1,
            'user_id' => $this->cashierUser->id,
            'user_uid' => $this->cashierUser->uid,
            'opening_balance' => 0,
            'expected_cash' => 44000,
            'cash_sales_total' => 44000,
            'status' => 'closed',
            'opened_at' => now()->subDay(),
            'closed_at' => now()->subDay()->addHours(8),
            'uid' => \Illuminate\Support\Str::uuid(),
            'store_uid' => \Illuminate\Support\Str::uuid()
        ]);
        
        // 2. Open a NEW session for today
        $activeSession = \App\Models\CashDrawerSession::create([
            'store_id' => 1,
            'user_id' => $this->cashierUser->id,
            'user_uid' => $this->cashierUser->uid,
            'opening_balance' => 0,
            'expected_cash' => 0,
            'cash_sales_total' => 0,
            'status' => 'open',
            'opened_at' => now(),
            'uid' => \Illuminate\Support\Str::uuid(),
            'store_uid' => \Illuminate\Support\Str::uuid()
        ]);
        
        // 3. Create a past sale tied to the past session manually
        $sale = Sale::create([
            'store_uid' => 1,
            'user_uid' => $this->cashierUser->uid,
            'nomor_transaksi' => 'TRX-PAST-1',
            'status' => 'completed',
            'subtotal' => 44000,
            'total' => 44000,
            'metode_pembayaran' => 'cash',
            'cash_amount' => 44000,
            'cash_drawer_session_uid' => $pastSession->uid,
        ]);
        
        $sale->items()->create([
            'product_uid' => $this->product2->uid,
            'nama_produk' => $this->product2->nama,
            'harga_satuan' => 22000,
            'kuantitas' => 2,
            'subtotal' => 44000,
        ]);
        
        // Create the original ledger entry mimicking it was paid to the register
        $registerAccountUid = \App\Models\AppSetting::resolveCashAccountUid(\App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID);
        CashLedger::create([
            'cash_account_uid' => $registerAccountUid,
            'amount' => 44000,
            'tipe' => 'inflow',
            'kategori' => 'sales',
            'sale_uid' => $sale->uid,
            'cash_drawer_session_uid' => $pastSession->uid,
        ]);
        
        // Set stock artificially to 8 (mimicking the past sale)
        $this->product2->update(['stok' => 8]);
        
        // Initial Account states
        $mainAccountUid = \App\Models\AppSetting::resolveCashAccountUid(\App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID);
        $mainAccount = CashAccount::find($mainAccountUid);
        $mainAccount->update(['saldo' => 44000]); // Assume cash was deposited
        
        // 4. Void the sale
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/transactions/{$sale->uid}/void", [
                'void_reason' => 'Customer complained day after',
            ])->assertOk();
            
        // 5. Verify expectations
        // A. Ledger reversal went to main account, not register
        $this->assertDatabaseHas('cash_ledger', [
            'sale_uid' => $sale->uid,
            'amount' => -44000,
            'tipe' => 'outflow',
            'cash_account_uid' => $mainAccountUid,
        ]);
        
        // B. Active session wasn't touched
        $activeSession->refresh();
        $this->assertEquals(0, $activeSession->expected_cash);
        $this->assertEquals(0, \App\Models\CashDrawerMovement::where('cash_drawer_session_uid', $activeSession->uid)->count());
        
        // C. Past session wasn't touched
        $pastSession->refresh();
        $this->assertEquals(44000, $pastSession->expected_cash);
    }

    public function test_voiding_debt_sale_reverses_member_debt(): void
    {
        $member = Member::create([
            'nama' => 'Test Member Debt Void',
            'kode' => 'MBR-DEBT-VOID',
            'status' => 'active',
            'hutang' => 0,
        ]);

        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'debt',
                'member_uid' => $member->uid,
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 1],
                ],
            ])->assertCreated();

        $this->assertEquals(22000, $member->fresh()->hutang);

        $saleUid = $response->json('data.uid');
        $sale = Sale::where('uid', $saleUid)->first();

        // Void the sale
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/transactions/{$sale->uid}/void", [
                'void_reason' => 'Wrong product entry',
            ])->assertOk();

        // Debt should be reversed
        $this->assertEquals(0, $member->fresh()->hutang);

        $sale->refresh();
        $this->assertEquals('void', $sale->status);
    }

    public function test_debt_sale_with_hybrid_downpayment(): void
    {
        $member = Member::create([
            'nama' => 'Test Member Debt DP',
            'kode' => 'MBR-DEBT-DP',
            'status' => 'active',
            'hutang' => 0,
        ]);

        // Total transaksi: 1x product2 (22000)
        // DP: cash_amount 5000, card_amount 7000. Sisa hutang = 22000 - 12000 = 10000.
        $response = $this->actingAs($this->cashierUser, 'sanctum')
            ->postJson('/api/v1/transactions', [
                'metode_pembayaran' => 'debt',
                'member_uid' => $member->uid,
                'cash_amount' => 5000,
                'card_amount' => 7000,
                'jenis_kartu' => 'debit',
                'nomor_kartu_akhir' => '1234',
                'referensi_edc' => 'EDC-HYBRID',
                'items' => [
                    ['product_uid' => $this->product2->uid, 'quantity' => 1],
                ],
            ])->assertCreated();

        $this->assertEquals(10000, $member->fresh()->hutang);

        $saleUid = $response->json('data.uid');
        $sale = Sale::find($saleUid);

        $this->assertEquals(5000, $sale->cash_amount);
        $this->assertEquals(7000, $sale->card_amount);
        $this->assertEquals(10000, $sale->debt_amount);

        // Kas Kasir (Register) bertambah 5000
        $registerAccount = CashAccount::where('tipe', 'register')->first();
        $this->assertEquals(5000, $registerAccount->fresh()->saldo);

        // Kas Bank (Bank) bertambah 7000
        $bankAccount = CashAccount::where('tipe', 'bank')->first();
        $this->assertEquals(7000, $bankAccount->fresh()->saldo);

        // Ledger cash inflow (register)
        $this->assertDatabaseHas('cash_ledger', [
            'sale_uid' => $saleUid,
            'cash_account_uid' => $registerAccount->uid,
            'amount' => 5000,
            'tipe' => 'inflow',
        ]);

        // Ledger bank inflow (bank)
        $this->assertDatabaseHas('cash_ledger', [
            'sale_uid' => $saleUid,
            'cash_account_uid' => $bankAccount->uid,
            'amount' => 7000,
            'tipe' => 'inflow',
        ]);
    }
}
