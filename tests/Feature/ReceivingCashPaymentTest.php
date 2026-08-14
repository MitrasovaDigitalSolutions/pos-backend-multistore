<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceivingCashPaymentTest extends TestCase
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
            'nama' => 'Supplier Test',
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
            'tipe' => 'bank',
        ]);

        GeneralLedger::query()->delete();
    }

    private function generateReceivingPayload($metode = 'cash', $accountId = null)
    {
        return [
            'supplier_uid' => $this->supplier->uid,
            'nomor_faktur' => 'INV-TEST-001',
            'metode_transaksi' => $metode,
            'cash_account_uid' => $accountId ?? $this->cashAccount->uid,
            'items' => [
                [
                    'product_uid' => $this->product->uid,
                    'kuantitas' => 10,
                    'harga_beli' => 50000,
                ],
            ],
        ];
    }

    /** compare-prices: weighted avg (stok × harga lama + qty × harga baru), alert naik & turun. */
    public function test_compare_prices_weighted_average_and_alert(): void
    {
        // Multistore disabled di test ini → stockPriceRecord() = Product itu sendiri.
        $this->product->stok = 40;
        $this->product->harga_beli = 8000;
        $this->product->harga_beli_avg = 8000;
        $this->product->harga_jual = 12000;
        $this->product->margin = 50;
        $this->product->save();

        $res = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/compare-prices', [
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'harga_beli' => 10000,
                        'kuantitas' => 10,
                    ],
                ],
            ])
            ->assertStatus(200)
            ->json('data.0');

        // (40 × 8000 + 10 × 10000) / 50 = 8400
        $this->assertEquals(8400, (int) $res['harga_beli_avg']);
        $this->assertEquals(10000, (int) $res['harga_beli_baru']);
        $this->assertTrue($res['perlu_alert']); // naik

        // Harga turun → alert tetap true.
        $resDown = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/compare-prices', [
                'items' => [
                    ['product_uid' => $this->product->uid, 'harga_beli' => 7000],
                ],
            ])
            ->assertStatus(200)
            ->json('data.0');

        $this->assertTrue($resDown['perlu_alert'], 'Harga turun harus tetap alert.');
        // Tanpa kuantitas → fallback simple average (8000 + 7000) / 2 = 7500
        $this->assertEquals(7500, (int) $resDown['harga_beli_avg']);
    }

    public function test_receiving_bulk_cash_success_creates_payment_and_gl()
    {
        $payload = $this->generateReceivingPayload('cash');

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(201);

        $receiving = StockReceiving::where('nomor_faktur', 'INV-TEST-001')->first();
        $this->assertEquals('completed', $receiving->status);
        $this->assertEquals('paid', $receiving->status_pembayaran);

        $payment = SupplierPayment::where('stock_receiving_uid', $receiving->uid)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(500000, $payment->jumlah_bayar);

        // Assert GL rows
        $this->cashAccount->refresh();
        $this->assertEquals(4500000, $this->cashAccount->saldo); // 5000000 - 500000
    }

    public function test_receiving_bulk_credit_does_not_create_payment()
    {
        $payload = $this->generateReceivingPayload('credit');

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(201);

        $receiving = StockReceiving::where('nomor_faktur', 'INV-TEST-001')->first();
        $this->assertEquals('completed', $receiving->status);
        $this->assertEquals('pending', $receiving->status_pembayaran);

        $payment = SupplierPayment::where('stock_receiving_uid', $receiving->uid)->first();
        $this->assertNull($payment);
    }

    public function test_receiving_cash_insufficient_balance_fails()
    {
        $this->cashAccount->update(['saldo' => 100000]); // Less than 500k

        $payload = $this->generateReceivingPayload('cash');
        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(422);

        // Should rollback
        $this->assertEquals(0, StockReceiving::count());
        $this->assertEquals(0, SupplierPayment::count());
    }

    public function test_receiving_cash_register_without_session_fails()
    {
        $registerAccount = CashAccount::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Kasir',
            'saldo' => 5000000,
            'tipe' => 'register',
        ]);

        $payload = $this->generateReceivingPayload('cash', $registerAccount->uid);
        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(422);

        $this->assertEquals(0, StockReceiving::count());
        $this->assertEquals(0, SupplierPayment::count());
    }

    public function test_receiving_store_then_complete_cash_creates_payment()
    {
        $payload = $this->generateReceivingPayload('cash');
        unset($payload['items']); // store() creates an empty draft, items added via updateItems

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving', $payload);
        $response->assertStatus(201);

        $receiving = StockReceiving::where('nomor_faktur', 'INV-TEST-001')->first();
        $this->assertNotNull($receiving);
        $this->assertEquals('draft', $receiving->status);

        $itemsResponse = $this->actingAs($this->user)->putJson("/api/v1/purchase/receiving/{$receiving->uid}/items", [
            'items' => [
                ['product_uid' => $this->product->uid, 'kuantitas' => 10, 'harga_beli' => 50000],
            ],
        ]);
        $itemsResponse->assertStatus(200);

        $completeResponse = $this->actingAs($this->user)->postJson("/api/v1/purchase/receiving/{$receiving->uid}/complete");
        $completeResponse->assertStatus(200);

        $receiving->refresh();
        $this->assertEquals('completed', $receiving->status);
        $this->assertEquals('paid', $receiving->status_pembayaran);

        $payment = SupplierPayment::where('stock_receiving_uid', $receiving->uid)->first();
        $this->assertNotNull($payment);
        // nilai_faktur null -> fallback sum(items kuantitas * harga_beli) = 10 * 50000
        $this->assertEquals(500000, $payment->jumlah_bayar);

        $this->cashAccount->refresh();
        $this->assertEquals(4500000, $this->cashAccount->saldo);
    }

    public function test_receiving_credit_with_down_payment_creates_partial_payment()
    {
        $payload = $this->generateReceivingPayload('credit');
        $payload['nilai_faktur'] = 500000; // frontend selalu mengisi nilai_faktur; recalculate memakai nilai_faktur
        $payload['nominal_bayar'] = 200000;

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(201);

        $receiving = StockReceiving::where('nomor_faktur', 'INV-TEST-001')->first();
        $this->assertEquals('completed', $receiving->status);
        $this->assertEquals('partial', $receiving->status_pembayaran);

        $payment = SupplierPayment::where('stock_receiving_uid', $receiving->uid)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(200000, $payment->jumlah_bayar);

        $this->cashAccount->refresh();
        $this->assertEquals(4800000, $this->cashAccount->saldo);

        // nilai_faktur null -> nominal jatuh ke sum(items) = 500000; sisa = 500000 - 200000
        $this->assertEquals(300000, $receiving->sisa_hutang);
    }

    public function test_receiving_credit_down_payment_exceeds_invoice_fails()
    {
        $payload = $this->generateReceivingPayload('credit');
        $payload['nominal_bayar'] = 600000; // > total items 500000

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(422);

        $this->assertEquals(0, StockReceiving::count());
        $this->assertEquals(0, SupplierPayment::count());
    }

    public function test_receiving_cash_ignores_nominal_bayar()
    {
        $payload = $this->generateReceivingPayload('cash');
        $payload['nominal_bayar'] = 100000; // ignored for cash -> full payment

        $response = $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);
        $response->assertStatus(201);

        $receiving = StockReceiving::where('nomor_faktur', 'INV-TEST-001')->first();
        $this->assertEquals('paid', $receiving->status_pembayaran);

        $payment = SupplierPayment::where('stock_receiving_uid', $receiving->uid)->first();
        $this->assertEquals(500000, $payment->jumlah_bayar);
    }

    public function test_void_receiving_cash_already_completed_fails_due_to_payment()
    {
        $payload = $this->generateReceivingPayload('cash');
        $this->actingAs($this->user)->postJson('/api/v1/purchase/receiving/bulk', $payload);

        $receiving = StockReceiving::first();

        $response = $this->actingAs($this->user)->postJson("/api/v1/purchase/receiving/{$receiving->uid}/void");
        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Tidak dapat membatalkan penerimaan yang sudah memiliki pembayaran supplier. Batalkan pembayaran terkait terlebih dahulu.');
    }
}
