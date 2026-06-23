<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrintReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $cashierUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'username' => 'admin_print',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');

        $this->cashierUser = User::create([
            'name' => 'Cashier User',
            'username' => 'cashier_print',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->cashierUser->assignRole('kasir');
    }

    public function test_cashier_cannot_access_print_reports(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi')
            ->assertStatus(403);
    }

    public function test_authorized_user_can_access_print_reports(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi');
            
        // Initially will be 404 because view won't exist, but won't be 403
        $this->assertNotEquals(403, $response->status());
    }

    public function test_report_layout_resolution(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi?paper_size=F4&orientation=landscape');
        
        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_laba_rugi_print_data(): void
    {
        // Seed necessary accounts
        $account = \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 5000000]);
        $category = \App\Models\ExpenseCategory::create(['nama' => 'Wifi', 'is_recurring' => true]);

        // Create product
        $product = \App\Models\Product::create([
            'nama' => 'Buku',
            'barcode' => '112233',
            'stok' => 20,
            'harga_beli' => 6000,
            'harga_jual' => 10000,
            'status' => 'active',
        ]);

        // Create sale today
        $sale = \App\Models\Sale::create([
            'nomor_transaksi' => 'TRX-99',
            'subtotal' => 10000,
            'total' => 10000,
            'metode_pembayaran' => 'cash',
            'status' => 'completed',
            'user_id' => $this->adminUser->id,
            'created_at' => now(),
        ]);
        $sale->items()->create([
            'product_id' => $product->id,
            'nama_produk' => 'Buku',
            'kuantitas' => 1,
            'harga_beli' => 6000,
            'harga_jual' => 10000,
            'harga_satuan' => 10000,
            'subtotal' => 10000,
        ]);

        // Create expense today
        \App\Models\Expense::create([
            'expense_category_id' => $category->id,
            'cash_account_id' => $account->id,
            'amount' => 3000,
            'tanggal' => now()->toDateString(),
            'user_id' => $this->adminUser->id,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        // Test with weekly interval
        $responseWeekly = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi?interval=weekly');
        $responseWeekly->assertOk();
        $responseWeekly->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $responseWeekly->getContent());

        // Test with monthly interval
        $responseMonthly = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/laba-rugi?interval=monthly');
        $responseMonthly->assertOk();
        $responseMonthly->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $responseMonthly->getContent());
    }

    public function test_pengeluaran_print_data(): void
    {
        $account = \App\Models\CashAccount::create(['id' => 2, 'nama' => 'Kas Utama', 'tipe' => 'main', 'saldo' => 5000000]);
        $category = \App\Models\ExpenseCategory::create(['nama' => 'Listrik', 'is_recurring' => true]);

        \App\Models\Expense::create([
            'expense_category_id' => $category->id,
            'cash_account_id' => $account->id,
            'amount' => 150000,
            'tanggal' => '2026-06-19',
            'catatan' => 'Tagihan PLN Juni',
            'user_id' => $this->adminUser->id,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/pengeluaran');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_pembelian_print_data(): void
    {
        // Setup supplier
        $supplier = \App\Models\Supplier::create(['nama' => 'PT USAHA BARU BAN', 'telepon' => '0271', 'alamat' => 'Solo']);
        
        // Setup product
        $product = \App\Models\Product::create([
            'nama' => 'BAN LUAR GT 1558012',
            'barcode' => 'GT155',
            'stok' => 10,
            'harga_beli' => 380060,
            'harga_jual' => 450000,
            'status' => 'active',
        ]);

        // Create stock receiving
        $receiving = \App\Models\StockReceiving::create([
            'nomor_penerimaan' => 'RCV-01',
            'supplier_id' => $supplier->id,
            'supplier' => $supplier->nama,
            'nomor_faktur' => 'R21-180626001',
            'tanggal_terima' => '2026-06-18',
            'nilai_faktur' => 1520240,
            'status' => 'completed',
            'status_pembayaran' => 'paid',
            'user_id' => $this->adminUser->id,
        ]);
        
        $receiving->items()->create([
            'product_id' => $product->id,
            'kuantitas' => 4,
            'harga_beli' => 380060,
        ]);

        // Create completed purchase return
        $purchaseReturn = \App\Models\PurchaseReturn::create([
            'store_id' => $receiving->store_id ?? 1,
            'nomor_retur' => 'PRT-20260619-TEST',
            'stock_receiving_id' => $receiving->id,
            'supplier_id' => $supplier->id,
            'tanggal_retur' => '2026-06-19',
            'total_nominal' => 380060,
            'status' => 'completed',
            'user_id' => $this->adminUser->id,
        ]);
        
        $purchaseReturn->items()->create([
            'product_id' => $product->id,
            'kuantitas' => 1,
            'harga_beli' => 380060,
        ]);

        // Create cash account
        $cashAccount = \App\Models\CashAccount::create([
            'nama' => 'Main Cashier Account',
            'tipe' => 'cash',
            'saldo' => 5000000,
        ]);

        // Create supplier payment
        $payment = \App\Models\SupplierPayment::create([
            'store_id' => $receiving->store_id ?? 1,
            'user_id' => $this->adminUser->id,
            'nomor_pembayaran' => 'TX-PAY-TEST',
            'stock_receiving_id' => $receiving->id,
            'jumlah_bayar' => 500000,
            'metode_pembayaran' => 'cash',
            'cash_account_id' => $cashAccount->id,
            'tanggal_bayar' => '2026-06-19',
            'status' => 'completed',
        ]);

        // Create purchase return credit settlement
        $settlement = \App\Models\PurchaseReturnSettlement::create([
            'store_id' => $receiving->store_id ?? 1,
            'purchase_return_id' => $purchaseReturn->id,
            'resolution_type' => 'credit',
            'amount' => 380060,
            'cash_account_id' => $cashAccount->id,
            'target_receiving_id' => $receiving->id,
            'nomor_transaksi' => 'TX-SETTLE-TEST',
            'status' => 'completed',
        ]);

        // Create purchase return refund settlement (return money)
        $refundSettlement = \App\Models\PurchaseReturnSettlement::create([
            'store_id' => $receiving->store_id ?? 1,
            'purchase_return_id' => $purchaseReturn->id,
            'resolution_type' => 'refund',
            'amount' => 100000,
            'cash_account_id' => $cashAccount->id,
            'nomor_transaksi' => 'TX-REF-TEST',
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/pembelian');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        // Test with include_items=false and include_payments=false
        $responseNoDetails = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/pembelian?include_items=false&include_payments=false');

        $responseNoDetails->assertOk();
        $responseNoDetails->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $responseNoDetails->getContent());
    }

    public function test_report_endpoints_return_json_data(): void
    {
        // Seed necessary accounts
        $account = \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 5000000]);
        $category = \App\Models\ExpenseCategory::create(['nama' => 'Wifi', 'is_recurring' => true]);

        // 1. Laba Rugi JSON
        $responseLabaRugi = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/laba-rugi');
        $responseLabaRugi->assertOk();
        $responseLabaRugi->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'from', 'to', 'interval', 'report_data', 'total_h_jual', 'total_hpp', 'total_diskon', 'total_laba_rugi'
            ]
        ]);

        // 2. Pengeluaran JSON
        $responsePengeluaran = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/pengeluaran');
        $responsePengeluaran->assertOk();
        $responsePengeluaran->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'from', 'to', 'expenses', 'total_amount'
            ]
        ]);

        // 3. Pembelian JSON
        $responsePembelian = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/pembelian');
        $responsePembelian->assertOk();
        $responsePembelian->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'from', 'to', 'receivings', 'total_amount', 'total_retur', 'total_net', 'total_hutang', 'include_items', 'include_payments'
            ]
        ]);
    }

    public function test_openapi_has_print_definitions(): void
    {
        $content = file_get_contents(public_path('openapi.json'));
        $this->assertStringContainsString('/api/v1/reports/print/laba-rugi', $content);
        $this->assertStringContainsString('/api/v1/reports/print/pengeluaran', $content);
        $this->assertStringContainsString('/api/v1/reports/print/pembelian', $content);
        $this->assertStringContainsString('/api/v1/reports/print/penjualan', $content);

        // Also assert the JSON endpoints exist
        $this->assertStringContainsString('/api/v1/reports/laba-rugi', $content);
        $this->assertStringContainsString('/api/v1/reports/pengeluaran', $content);
        $this->assertStringContainsString('/api/v1/reports/pembelian', $content);
        $this->assertStringContainsString('/api/v1/reports/penjualan', $content);
    }

    public function test_cashier_cannot_access_penjualan_reports(): void
    {
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/reports/penjualan')
            ->assertStatus(403);
            
        $this->actingAs($this->cashierUser, 'sanctum')
            ->getJson('/api/v1/reports/print/penjualan')
            ->assertStatus(403);
    }

    public function test_authorized_user_can_access_penjualan_reports(): void
    {
        // Seed necessary account
        \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 5000000]);

        // Create a product
        $product = \App\Models\Product::create([
            'nama' => 'BAN LUAR GT 1558012',
            'barcode' => 'GT155',
            'stok' => 10,
            'harga_beli' => 380060,
            'harga_jual' => 450000,
            'status' => 'active',
        ]);

        // Create completed sale
        $sale = \App\Models\Sale::create([
            'nomor_transaksi' => 'TRX-202606190001',
            'subtotal' => 450000,
            'total' => 450000,
            'metode_pembayaran' => 'cash',
            'status' => 'completed',
            'user_id' => $this->adminUser->id,
        ]);
        $sale->created_at = '2026-06-19 10:00:00';
        $sale->save();

        $sale->items()->create([
            'product_id' => $product->id,
            'nama_produk' => $product->nama,
            'kuantitas' => 1,
            'harga_beli' => 380060,
            'harga_jual' => 450000,
            'harga_satuan' => 450000,
            'subtotal' => 450000,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/penjualan?from=2026-06-19&to=2026-06-19');

        $response->assertOk();
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'from', 'to', 'sales', 'receivings', 'total_amount', 'total_retur', 'total_net', 'total_hutang', 'include_items', 'include_payments'
            ]
        ]);
        
        $sales = $response->json('data.sales');
        $this->assertCount(1, $sales);
        $this->assertEquals('TRX-202606190001', $sales[0]['no_faktur']);
        $this->assertEquals('Umum', $sales[0]['supplier']);
        $this->assertEquals('LUNAS', $sales[0]['pembayaran']);
        $this->assertEquals(450000, $sales[0]['jumlah']);
        $this->assertEquals(0, $sales[0]['retur']);
        $this->assertEquals(450000, $sales[0]['total_net']);
        $this->assertEquals(0, $sales[0]['hutang']);
        
        // Assert nested items structure
        $this->assertArrayHasKey('daftar_barang', $sales[0]);
        $this->assertCount(1, $sales[0]['daftar_barang']);
        $this->assertEquals('BAN LUAR GT 1558012', $sales[0]['daftar_barang'][0]['nama_barang']);
        $this->assertEquals(1, $sales[0]['daftar_barang'][0]['qty_beli']);
        $this->assertEquals(450000, $sales[0]['daftar_barang'][0]['harga_beli']);
        $this->assertEquals(450000, $sales[0]['daftar_barang'][0]['subtotal_net']);
        
        // Assert payment history structure
        $this->assertArrayHasKey('riwayat_pembayaran', $sales[0]);
        $this->assertEquals(450000, $sales[0]['riwayat_pembayaran']['total_dibayar_bersih']);
        $this->assertCount(1, $sales[0]['riwayat_pembayaran']['history']);
        $this->assertEquals('CASH', $sales[0]['riwayat_pembayaran']['history'][0]['metode_akun']);
        $this->assertEquals(450000, $sales[0]['riwayat_pembayaran']['history'][0]['jumlah_bayar']);
    }

    public function test_penjualan_print_data(): void
    {
        // Seed necessary account
        \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 5000000]);

        // Create product
        $product = \App\Models\Product::create([
            'nama' => 'BAN LUAR GT 1558012',
            'barcode' => 'GT155',
            'stok' => 10,
            'harga_beli' => 380060,
            'harga_jual' => 450000,
            'status' => 'active',
        ]);

        // Create completed sale
        $sale = \App\Models\Sale::create([
            'nomor_transaksi' => 'TRX-202606190002',
            'subtotal' => 450000,
            'total' => 450000,
            'metode_pembayaran' => 'cash',
            'status' => 'completed',
            'user_id' => $this->adminUser->id,
        ]);
        $sale->created_at = '2026-06-19 11:00:00';
        $sale->save();

        $sale->items()->create([
            'product_id' => $product->id,
            'nama_produk' => $product->nama,
            'kuantitas' => 1,
            'harga_beli' => 380060,
            'harga_jual' => 450000,
            'harga_satuan' => 450000,
            'subtotal' => 450000,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/penjualan?from=2026-06-19&to=2026-06-19');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        // Test with include_items=false and include_payments=false
        $responseNoDetails = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/penjualan?from=2026-06-19&to=2026-06-19&include_items=false&include_payments=false');

        $responseNoDetails->assertOk();
        $responseNoDetails->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $responseNoDetails->getContent());
    }
}
