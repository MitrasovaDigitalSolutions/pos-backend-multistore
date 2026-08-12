<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\Product;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\SupplierPayment;
use App\Models\StockReceiving;
use App\Models\StockReceivingItem;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class BulkPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $user;
    private Product $product;
    private Supplier $supplier;
    private CashAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        
        $this->seed(RolePermissionSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        
        $this->store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Test',
            'alamat' => 'Alamat',
            'status' => 'active',
        ]);
        
        $this->user = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->user->assignRole('admin');
        $this->user->stores()->attach($this->store->uid);
        
        $this->supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Supplier Test'
        ]);
        
        $this->product = Product::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Produk Test',
            'sku' => 'SKU-01',
            'tipe_produk' => 'standar',
            'status' => 'active',
            'harga_beli' => 40000,
            'harga_jual' => 60000,
        ]);
        
        $this->cashAccount = CashAccount::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Bank BCA',
            'saldo' => 5000000,
            'tipe' => 'bank'
        ]);
    }

    private function createCompletedReceiving(int $amount, string $statusPembayaran = 'pending'): StockReceiving
    {
        $receiving = StockReceiving::create([
            'store_uid' => $this->store->uid,
            'user_uid' => $this->user->uid,
            'supplier_uid' => $this->supplier->uid,
            'nomor_penerimaan' => 'RCV-' . Str::random(5),
            'nomor_faktur' => 'INV-' . Str::random(5),
            'tanggal_penerimaan' => now(),
            'metode_transaksi' => 'credit',
            'status' => 'completed',
            'status_pembayaran' => $statusPembayaran,
            'nilai_faktur' => $amount,
        ]);

        StockReceivingItem::create([
            'stock_receiving_uid' => $receiving->uid,
            'product_uid' => $this->product->uid,
            'kuantitas' => 1,
            'harga_beli' => $amount,
        ]);

        return $receiving;
    }

    public function test_bulk_payment_success()
    {
        $r1 = $this->createCompletedReceiving(100000);
        $r2 = $this->createCompletedReceiving(200000);
        $r3 = $this->createCompletedReceiving(150000);

        $payload = [
            'receiving_uids' => [$r1->uid, $r2->uid, $r3->uid],
            'cash_account_uid' => $this->cashAccount->uid,
            'tanggal_bayar' => now()->toDateString(),
            'metode_pembayaran' => 'transfer',
            'catatan' => 'Bulk pay test'
        ];

        $response = $this->actingAs($this->user)
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/payment/bulk', $payload);

        $response->assertStatus(201);
        $response->assertJsonCount(3, 'data');
        
        $this->assertEquals('paid', $r1->refresh()->status_pembayaran);
        $this->assertEquals('paid', $r2->refresh()->status_pembayaran);
        $this->assertEquals('paid', $r3->refresh()->status_pembayaran);

        $this->cashAccount->refresh();
        $this->assertEquals(5000000 - 450000, $this->cashAccount->saldo);
    }

    public function test_bulk_payment_fails_on_already_paid_receiving()
    {
        $r1 = $this->createCompletedReceiving(100000);
        
        $r2 = $this->createCompletedReceiving(200000, 'paid');
        SupplierPayment::create([
            'store_uid' => $this->store->uid,
            'user_uid' => $this->user->uid,
            'stock_receiving_uid' => $r2->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'nomor_pembayaran' => 'PAY-OLD',
            'jumlah_bayar' => 200000,
            'metode_pembayaran' => 'transfer',
            'tanggal_bayar' => now(),
            'status' => 'completed'
        ]);
        
        $r3 = $this->createCompletedReceiving(150000);

        $payload = [
            'receiving_uids' => [$r1->uid, $r2->uid, $r3->uid],
            'cash_account_uid' => $this->cashAccount->uid,
            'tanggal_bayar' => now()->toDateString(),
            'metode_pembayaran' => 'transfer',
        ];

        $initialPaymentCount = SupplierPayment::count();

        $response = $this->actingAs($this->user)
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/payment/bulk', $payload);

        $response->assertStatus(422);
        $response->assertJsonPath('message', "Penerimaan barang {$r2->no_faktur} tidak memiliki sisa hutang (sudah lunas).");

        $this->assertEquals($initialPaymentCount, SupplierPayment::count());
    }

    public function test_bulk_payment_fails_insufficient_balance()
    {
        $r1 = $this->createCompletedReceiving(3000000);
        $r2 = $this->createCompletedReceiving(3000000); // Total 6m > 5m saldo

        $payload = [
            'receiving_uids' => [$r1->uid, $r2->uid],
            'cash_account_uid' => $this->cashAccount->uid,
            'tanggal_bayar' => now()->toDateString(),
            'metode_pembayaran' => 'transfer',
        ];

        $response = $this->actingAs($this->user)
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/payment/bulk', $payload);

        $response->assertStatus(422);
        $this->assertEquals(0, SupplierPayment::count());
    }

    public function test_bulk_payment_fails_draft_receiving()
    {
        $r1 = $this->createCompletedReceiving(100000);
        
        $r2 = StockReceiving::create([
            'store_uid' => $this->store->uid,
            'user_uid' => $this->user->uid,
            'supplier_uid' => $this->supplier->uid,
            'nomor_penerimaan' => 'RCV-DRAFT',
            'nomor_faktur' => 'INV-DRAFT',
            'tanggal_penerimaan' => now(),
            'metode_transaksi' => 'credit',
            'status' => 'draft',
            'status_pembayaran' => 'pending',
            'nilai_faktur' => 100000,
        ]);

        $payload = [
            'receiving_uids' => [$r1->uid, $r2->uid],
            'cash_account_uid' => $this->cashAccount->uid,
            'tanggal_bayar' => now()->toDateString(),
            'metode_pembayaran' => 'transfer',
        ];

        $response = $this->actingAs($this->user)
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/payment/bulk', $payload);

        $response->assertStatus(422);
        $response->assertJsonPath('message', "Penerimaan barang {$r2->no_faktur} belum selesai.");
    }

    public function test_bulk_payment_validation()
    {
        $response = $this->actingAs($this->user)
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/purchase/payment/bulk', []);

        $response->assertStatus(422);
    }
}