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
        $response->assertSee('8.5in 13in landscape'); // F4 size mapping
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
        $response->assertSee('PENJUALAN BARANG');
        $response->assertSee('PENGELUARAN / BIAYA');
        $response->assertSee('Rp 10.000'); // Sales HJual
        $response->assertSee('-Rp 3.000'); // Expense amount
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
        $response->assertSee('LAPORAN OPERASIONAL PENGELUARAN');
        $response->assertSee('Listrik');
        $response->assertSee('Tagihan PLN Juni');
        $response->assertSee('Kas Utama');
        $response->assertSee('Rp 150.000');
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

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/print/pembelian');

        $response->assertOk();
        $response->assertSee('LAPORAN PEMBELIAN');
        $response->assertSee('PT USAHA BARU BAN');
        $response->assertSee('R21-180626001');
        $response->assertSee('BAN LUAR GT 1558012');
        $response->assertSee('Rp 1.520.240'); // total faktur
        $response->assertSee('Rp 380.060'); // item harga_beli
    }

    public function test_openapi_has_print_definitions(): void
    {
        $content = file_get_contents(public_path('openapi.json'));
        $this->assertStringContainsString('/api/v1/reports/print/laba-rugi', $content);
        $this->assertStringContainsString('/api/v1/reports/print/pengeluaran', $content);
        $this->assertStringContainsString('/api/v1/reports/print/pembelian', $content);
    }
}
