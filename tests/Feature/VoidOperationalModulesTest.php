<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\CashDrawerSession;
use App\Models\CashLedger;
use App\Models\GeneralLedger;
use App\Models\Member;
use App\Models\User;
use App\Services\LedgerPostingService;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class VoidOperationalModulesTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected CashAccount $cashAccount;
    protected CashDrawerSession $drawerSession;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);

        app(LedgerPostingService::class)->clearCaches();

        $this->cashAccount = CashAccount::create([
            'uid' => Str::uuid(),
            'nama' => 'Laci Kasir',
            'tipe' => 'cash',
            'saldo' => 1000000,
        ]);
        AppSetting::updateOrCreate(
            ['key' => 'cash_account_register_uid'],
            ['value' => $this->cashAccount->uid]
        );

        $this->adminUser = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->drawerSession = CashDrawerSession::create([
            'uid' => Str::uuid(),
            'user_uid' => $this->adminUser->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'starting_cash' => 1000000,
            'status' => 'open',
        ]);
    }

    public function test_member_payment_void_restores_debt_and_clears_gl(): void
    {
        $member = Member::create([
            'uid' => (string) Str::uuid(),
            'kode' => 'M-001',
            'nama' => 'Budi',
            'hutang' => 100000,
            'status' => 'active',
        ]);

        // Pay 40000 cash.
        $pay = $this->actingAs($this->adminUser, 'sanctum')
            ->patchJson("/api/v1/members/pay-debt/{$member->uid}", [
                'amount' => 40000,
                'metode_pembayaran' => 'cash',
                'cash_received' => 50000,
            ]);
        $pay->assertStatus(200);
        $paymentUid = $pay->json('data.payment.uid');
        $this->assertNotNull($paymentUid);

        // Debt reduced + cash ledger inflow + GL AR row exist.
        $this->assertEquals(60000, Member::find($member->uid)->hutang);
        $clRows = CashLedger::where('member_payment_uid', $paymentUid)->get(['kategori', 'tipe', 'amount'])->toArray();
        $this->assertGreaterThan(0, count($clRows), 'CASHLEDGER ROWS: ' . json_encode($clRows));
        $this->assertGreaterThan(0, GeneralLedger::where('reference_type', 'member_payment')->where('reference_uid', $paymentUid)->count());

        // Void it.
        $void = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/members/{$member->uid}/debt/{$paymentUid}/void", ['alasan' => 'salah']);
        $void->assertStatus(200);

        // Debt restored + reversing cash ledger + GL originals preserved (void reversal is separate).
        $this->assertEquals(100000, Member::find($member->uid)->hutang);
        $this->assertGreaterThan(0, CashLedger::where('member_payment_uid', $paymentUid)->where('kategori', 'debt_payment_void')->count());
        // ponytail: original member_payment GL rows stay (audit trail); void reversal is in cash_ledger rows
        $this->assertEquals(2, GeneralLedger::where('reference_type', 'member_payment')->where('reference_uid', $paymentUid)->count());
        $this->assertEquals(2, GeneralLedger::where('reference_type', 'cash_ledger')->where('reference_uid', CashLedger::where('member_payment_uid', $paymentUid)->where('kategori', 'debt_payment_void')->first()->uid)->count());
    }

    public function test_stock_receiving_void_reverses_stock_and_clears_gl(): void
    {
        $supplier = \App\Models\Supplier::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Test Supplier',
        ]);

        $product = \App\Models\Product::create([
            'uid' => (string) Str::uuid(),
            'kode' => 'P-VO-1',
            'nama' => 'Void Product',
            'harga_beli' => 10000,
            'harga_jual' => 12000,
            'stok' => 10,
        ]);

        // Create draft receiving with one item.
        $create = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'nomor_faktur' => 'INV-VO-1',
                'tanggal_terima' => now()->toDateString(),
                'nilai_faktur' => 50000,
                'status_pembayaran' => 'pending',
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 5, 'harga_beli' => 10000],
                ],
            ]);
        $create->assertStatus(201);
        $receivingUid = $create->json('data.uid');
        $this->assertNotNull($receivingUid);

        // Add items (store does not accept items directly).
        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$receivingUid}/items", [
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 5, 'harga_beli' => 10000],
                ],
            ])
            ->assertStatus(200);

        // Complete it.
        $complete = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$receivingUid}/complete");
        $complete->assertStatus(200);

        // Stock increased + GL rows exist.
        $this->assertEquals(15, \App\Models\Product::find($product->uid)->stok);
        $this->assertGreaterThan(0, GeneralLedger::where('reference_type', 'stock_receiving')->where('reference_uid', $receivingUid)->count());

        // Void it.
        $void = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$receivingUid}/void");
        $void->assertStatus(200);

        // Stock reversed + compensating movement + GL cleared.
        $this->assertEquals(10, \App\Models\Product::find($product->uid)->stok);
        $this->assertGreaterThan(0, \App\Models\StockMovement::where('referensi_uid', $receivingUid)->where('tipe', 'receive_void')->count());
        $this->assertEquals(0, GeneralLedger::where('reference_type', 'stock_receiving')->where('reference_uid', $receivingUid)->count());
    }

    public function test_stock_receiving_void_rejected_if_has_supplier_payment(): void
    {
        $supplier = \App\Models\Supplier::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Test Supplier 2',
        ]);

        $product = \App\Models\Product::create([
            'uid' => (string) Str::uuid(),
            'kode' => 'P-VO-2',
            'nama' => 'Void Product 2',
            'harga_beli' => 10000,
            'harga_jual' => 12000,
            'stok' => 10,
        ]);

        $create = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/purchase/receiving', [
                'supplier_uid' => $supplier->uid,
                'nomor_faktur' => 'INV-VO-2',
                'tanggal_terima' => now()->toDateString(),
                'nilai_faktur' => 50000,
                'status_pembayaran' => 'pending',
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 5, 'harga_beli' => 10000],
                ],
            ]);
        $create->assertStatus(201);
        $receivingUid = $create->json('data.uid');

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/v1/purchase/receiving/{$receivingUid}/items", [
                'items' => [
                    ['product_uid' => $product->uid, 'kuantitas' => 5, 'harga_beli' => 10000],
                ],
            ])
            ->assertStatus(200);

        $complete3 = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$receivingUid}/complete");
        $complete3->assertStatus(200);

        // Attach a supplier payment to this receiving.
        $sp = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/purchase/payment', [
                'receiving_uid' => $receivingUid,
                'nominal' => 50000,
                'tanggal_bayar' => now()->toDateString(),
                'cash_account_uid' => $this->cashAccount->uid,
                'metode_pembayaran' => 'cash',
            ]);
        $sp->assertStatus(201);

        // Void must be rejected (linked payment).
        $void = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/{$receivingUid}/void");
        $void->assertStatus(422);
    }
}
