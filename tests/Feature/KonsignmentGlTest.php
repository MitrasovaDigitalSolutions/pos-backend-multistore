<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\TransactionController;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\ChartOfAccount;
use App\Models\ConsignmentPayment;
use App\Models\ConsignmentReceiving;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ConsignmentService;
use App\Services\LedgerPostingService;
use App\Services\SaleService;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class KonsignmentGlTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Store $storeA;

    protected Product $product;

    protected Supplier $supplier;

    protected CashAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_consignment',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true]);

        // Seed COA tree + mappings globally
        (new \Database\Seeders\ChartOfAccountSeeder)->run();
        (new \Database\Seeders\TransactionCoaMappingSeeder)->run();

        // Per-store cash account + settings
        config(['multistore.enabled' => true]);
        (new StoreSeeder)->seed($this->storeA);
        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Supplier Titipan',
            'store_uid' => $this->storeA->uid,
        ]);

        $this->cashAccount = CashAccount::withoutGlobalScopes()->where('store_uid', $this->storeA->uid)->where('tipe', 'cash')->firstOrFail();
        $this->cashAccount->update(['saldo' => 1000000]);

        $this->product = Product::create([
            'nama' => 'Produk Konsinyasi',
            'harga_beli' => 8000,
            'harga_jual' => 12000,
            'harga_beli_avg' => 8000,
            'stok' => 0,
        ]);
        $rec = $this->product->storeRecordOrCreate($this->storeA->uid);
        $rec->stok = 0;
        $rec->harga_beli = 8000;
        $rec->harga_jual = 12000;
        $rec->margin = 50.0;
        $rec->save();
    }

    private function bindStore(): void
    {
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($this->storeA));
    }

    private function service(): ConsignmentService
    {
        return app(ConsignmentService::class);
    }

    private function coaUid(string $kode): string
    {
        return ChartOfAccount::where('kode', $kode)->firstOrFail()->uid;
    }

    private function createCompletedReceiving(int $qty = 10, int $hargaBeli = 8000): ConsignmentReceiving
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $storeReq = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->toDateString(),
            'tanggal_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => $qty,
                'harga_beli' => $hargaBeli,
            ]],
        ]);
        $storeReq->setUserResolver(fn () => $this->admin);
        $this->service()->store($storeReq);

        $receiving = ConsignmentReceiving::first();
        $completeReq = new Request;
        $completeReq->setUserResolver(fn () => $this->admin);
        $this->service()->complete($receiving->uid, $completeReq);

        return $receiving->fresh(['items']);
    }

    private function checkout(int $qty): Sale
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $request = new Request([
            'items' => [[
                'product_uid' => $this->product->uid,
                'quantity' => $qty,
            ]],
            'metode_pembayaran' => 'cash',
            'cash_received' => 1000000,
        ]);
        $request->setUserResolver(fn () => $this->admin);

        $response = app(SaleService::class)->createSale($request);

        return Sale::latest('created_at')->first();
    }

    private function pay(int $jumlahBayar): ConsignmentPayment
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $receiving = ConsignmentReceiving::first();

        $payReq = new Request([
            'jumlah_bayar' => $jumlahBayar,
            'cash_account_uid' => $this->cashAccount->uid,
            'tanggal_bayar' => now()->toDateString(),
        ]);
        $payReq->setUserResolver(fn () => $this->admin);
        $this->service()->createPayment($receiving->uid, $payReq);

        return ConsignmentPayment::first();
    }

    /** compare-prices konsinyasi: weighted avg pakai kuantitas + alert naik/turun. */
    public function test_compare_prices_weighted_average_and_alert(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $rec = $this->product->storeRecord($this->storeA->uid);
        $rec->stok = 40;
        $rec->harga_beli = 8000;
        $rec->harga_jual = 12000;
        $rec->margin = 50.0;
        $rec->save();

        // Naik: qty 10 harga 10000 → avg = (40×8000 + 10×10000)/50 = 8400, alert true.
        $up = $this->postJson('/api/v1/consignment/receiving/compare-prices', [
            'items' => [
                ['product_uid' => $this->product->uid, 'harga_beli' => 10000, 'kuantitas' => 10],
            ],
        ])->assertStatus(200)->json('data.0');

        $this->assertSame(8400, (int) $up['harga_beli_avg']);
        $this->assertTrue($up['perlu_alert']);

        // Turun tanpa qty: simple avg fallback, alert tetap true (harga berubah turun).
        $down = $this->postJson('/api/v1/consignment/receiving/compare-prices', [
            'items' => [
                ['product_uid' => $this->product->uid, 'harga_beli' => 7000],
            ],
        ])->assertStatus(200)->json('data.0');

        $this->assertSame(7500, (int) $down['harga_beli_avg']);
        $this->assertTrue($down['perlu_alert']);
    }

    /** Terima konsinyasi: stok naik, TANPA GL, movement consignment_in. */
    public function test_receive_is_off_book(): void
    {
        $receiving = $this->createCompletedReceiving();

        $this->assertEquals(10, $this->product->storeRecord($this->storeA->uid)->stok);
        $this->assertEquals(0, GeneralLedger::where('reference_type', 'consignment_payment')->count());
        $this->assertEquals(1, StockMovement::where('tipe', 'consignment_in')->count());
        $this->assertEquals('completed', $receiving->status);
    }

    /** Terima dengan update_harga_jual: harga jual produk-toko ikut ter-update. */
    public function test_receive_updates_selling_price(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $storeReq = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'harga_beli' => 8000,
                'update_harga_jual' => true,
                'harga_jual_baru' => 14000,
            ]],
        ]);
        $storeReq->setUserResolver(fn () => $this->admin);
        $this->service()->store($storeReq);

        $receiving = ConsignmentReceiving::first();
        $completeReq = new Request;
        $completeReq->setUserResolver(fn () => $this->admin);
        $this->service()->complete($receiving->uid, $completeReq);

        $rec = $this->product->storeRecord($this->storeA->uid);
        $this->assertEquals(14000, $rec->harga_jual);
        $this->assertEqualsWithDelta(75.0, (float) $rec->margin, 0.01);
    }

    /** Jual konsinyasi: Dr 5-1800 / Cr 2-1150, qty_terjual bertambah, stok turun. */
    public function test_consignment_sale_posts_ap_gl(): void
    {
        $receiving = $this->createCompletedReceiving();

        $sale = $this->checkout(4);

        $item = $sale->items()->first();
        $this->assertNotNull($item->consignment_receiving_item_uid);
        $this->assertEquals(8000, $item->harga_beli);

        $rows = GeneralLedger::where('reference_type', 'sale')->where('reference_uid', $sale->uid)->get();
        $coaCogs = $this->coaUid('5-1100');
        $coaAp = $this->coaUid('2-1150');
        $coaInventory = $this->coaUid('1-1400');

        $this->assertTrue($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaCogs && $r->debit == 32000));
        $this->assertTrue($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaAp && $r->credit == 32000));
        $this->assertFalse($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaInventory));

        $consItem = $receiving->items()->first();
        $this->assertEquals(4, $consItem->qty_terjual);
        $this->assertEquals(6, $this->product->storeRecord($this->storeA->uid)->stok);
        $this->assertEquals(32000, $receiving->fresh()->sisa_hutang);
    }

    /** Sale produk biasa: tetap Cr 1-1300, tidak terpengaruh modul konsinyasi. */
    public function test_regular_sale_unaffected(): void
    {
        // Produk biasa dengan stok toko sendiri, tanpa sesi konsinyasi
        $regular = Product::create([
            'nama' => 'Produk Biasa',
            'harga_beli' => 5000,
            'harga_jual' => 9000,
            'harga_beli_avg' => 5000,
            'stok' => 0,
        ]);
        $rec = $regular->storeRecordOrCreate($this->storeA->uid);
        $rec->stok = 10;
        $rec->harga_beli = 5000;
        $rec->save();

        $this->actingAs($this->admin);
        $this->bindStore();

        $request = new Request([
            'items' => [['product_uid' => $regular->uid, 'quantity' => 2]],
            'metode_pembayaran' => 'cash',
            'cash_received' => 1000000,
        ]);
        $request->setUserResolver(fn () => $this->admin);
        app(SaleService::class)->createSale($request);

        $sale = Sale::latest('created_at')->first();
        $rows = GeneralLedger::where('reference_type', 'sale')->where('reference_uid', $sale->uid)->get();
        $coaInventory = $this->coaUid('1-1400');
        $coaAp = $this->coaUid('2-1150');

        $this->assertTrue($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaInventory && $r->credit == 10000));
        $this->assertFalse($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaAp));
        $this->assertNull($sale->items()->first()->consignment_receiving_item_uid);
    }

    /** Payment: auto-return sisa + Dr 2-1150 / Cr kas + sesi closed. */
    public function test_payment_returns_remaining_and_closes(): void
    {
        $receiving = $this->createCompletedReceiving();
        $this->checkout(4);

        $payment = $this->pay(32000);

        // Auto-return: sisa 6 dikembalikan, stok jadi 0, qty_diretur = 6
        $consItem = $receiving->items()->first();
        $this->assertEquals(6, $consItem->qty_diretur);
        $this->assertEquals(0, $this->product->storeRecord($this->storeA->uid)->stok);
        $this->assertEquals(1, StockMovement::where('tipe', 'consignment_return')->count());

        // GL: Dr 2-1150 / Cr kas (1-1000)
        $rows = GeneralLedger::where('reference_type', 'consignment_payment')->where('reference_uid', $payment->uid)->get();
        $coaAp = $this->coaUid('2-1150');
        $coaKas = $this->coaUid('1-1000');
        $this->assertTrue($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaAp && $r->debit == 32000));
        $this->assertTrue($rows->contains(fn ($r) => $r->chart_of_account_uid === $coaKas && $r->credit == 32000));

        // Closed
        $this->assertEquals('closed', $receiving->fresh()->status);
    }

    /** Bayar melebihi sisa hutang ditolak. */
    public function test_payment_over_debt_rejected(): void
    {
        $this->createCompletedReceiving();
        $this->checkout(4);

        $this->expectException(ValidationException::class);
        $this->pay(50000);
    }

    /** Pelunasan 0 (tanpa penjualan): retur semua sisa + tutup sesi, tanpa ledger/GL. */
    public function test_payment_zero_closes_without_ledger(): void
    {
        $receiving = $this->createCompletedReceiving();
        $this->assertEquals(0, $receiving->sisa_hutang);

        $payment = $this->pay(0);

        $this->assertEquals(0, $payment->jumlah_bayar);

        // Auto-return: semua sisa dikembalikan
        $consItem = $receiving->items()->first();
        $this->assertEquals(10, $consItem->qty_diretur);
        $this->assertEquals(0, $this->product->storeRecord($this->storeA->uid)->stok);

        // Tanpa ledger/GL (pembayaran 0 tidak menyentuh kas)
        $this->assertEquals(0, CashLedger::where('consignment_payment_uid', $payment->uid)->count());
        $this->assertEquals(0, GeneralLedger::where('reference_type', 'consignment_payment')->where('reference_uid', $payment->uid)->count());

        // Sesi tertutup
        $this->assertEquals('closed', $receiving->fresh()->status);
    }

    /** Void receiving diblokir setelah ada pembayaran. */
    public function test_void_receiving_blocked_after_payment(): void
    {
        $receiving = $this->createCompletedReceiving();
        $this->checkout(4);
        $this->pay(32000);

        $this->actingAs($this->admin);
        $this->bindStore();
        $res = $this->service()->void($receiving->uid, new Request);
        $this->assertEquals(422, $res->getStatusCode());
    }

    /** Void sale konsinyasi: alokasi qty_terjual dibalik. */
    public function test_sale_void_reverses_allocation(): void
    {
        $receiving = $this->createCompletedReceiving();
        $sale = $this->checkout(4);

        $consItem = $receiving->items()->first();
        $this->assertEquals(4, $consItem->qty_terjual);

        $this->actingAs($this->admin);
        $this->bindStore();

        // Void via controller flow (status transition triggers Sale::booted)
        $request = new Request(['void_reason' => 'salah input']);
        $request->setUserResolver(fn () => $this->admin);
        $controller = app(TransactionController::class);
        $controller->void($request, $sale->uid);

        $this->assertEquals(0, $consItem->fresh()->qty_terjual);
        $this->assertEquals('void', $sale->fresh()->status);
    }

    /** Void sale konsinyasi: GL asli dipertahankan (audit trail) + reversal CashLedger dibuat. */
    public function test_sale_void_keeps_gl_and_reverses_cash(): void
    {
        $receiving = $this->createCompletedReceiving();
        $sale = $this->checkout(4);

        $this->actingAs($this->admin);
        $this->bindStore();
        $request = new Request(['void_reason' => 'salah input']);
        $request->setUserResolver(fn () => $this->admin);
        app(TransactionController::class)->void($request, $sale->uid);

        // ponytail: GeneralLedgerObserver skips re-post on sale void (audit trail kept);
        // reversal handled via CashLedger kategori sale_void.
        $rows = GeneralLedger::where('reference_type', 'sale')->where('reference_uid', $sale->uid)->get();
        $this->assertCount(4, $rows);

        $this->assertDatabaseHas('cash_ledger', [
            'sale_uid' => $sale->uid,
            'kategori' => 'sale_void',
        ]);
    }

    /** tanggal_jatuh_tempo wajib diisi saat store. */
    public function test_store_requires_due_date(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $storeReq = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'harga_beli' => 8000,
            ]],
        ]);
        $storeReq->setUserResolver(fn () => $this->admin);

        $this->expectException(ValidationException::class);
        $this->service()->store($storeReq);
    }

    /** Jatuh tempo tersimpan dan belum overdue. */
    public function test_due_date_stored_and_not_overdue_when_future(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $storeReq = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->toDateString(),
            'tanggal_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'harga_beli' => 8000,
            ]],
        ]);
        $storeReq->setUserResolver(fn () => $this->admin);
        $this->service()->store($storeReq);

        $receiving = ConsignmentReceiving::first();
        $this->assertNotNull($receiving->tanggal_jatuh_tempo);
        $this->assertFalse($receiving->is_overdue);
    }

    /** Overdue hanya jika jatuh tempo lewat DAN sisa hutang > 0. */
    public function test_overdue_when_due_date_passed_and_debt_remaining(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $storeReq = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->subDays(40)->toDateString(),
            'tanggal_jatuh_tempo' => now()->subDays(10)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 10,
                'harga_beli' => 8000,
            ]],
        ]);
        $storeReq->setUserResolver(fn () => $this->admin);
        $this->service()->store($storeReq);

        $receiving = ConsignmentReceiving::first();
        $completeReq = new Request;
        $completeReq->setUserResolver(fn () => $this->admin);
        $this->service()->complete($receiving->uid, $completeReq);

        // Sisa hutang > 0 (barang laku 4 x 8000, belum dibayar)
        $this->checkout(4);
        $this->assertEquals(32000, $receiving->fresh()->sisa_hutang);

        $this->assertTrue($receiving->fresh()->is_overdue);
    }

    /** storeAndComplete: langsung completed, stok naik, tanpa draft tersisa. */
    public function test_store_and_complete_direct(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore();

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->toDateString(),
            'tanggal_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 5,
                'harga_beli' => 8000,
            ]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $res = $this->service()->storeAndComplete($req);

        $this->assertEquals(201, $res->getStatusCode());

        $receiving = ConsignmentReceiving::first();
        $this->assertEquals('completed', $receiving->status);
        $this->assertEquals(5, $this->product->storeRecord($this->storeA->uid)->stok);
        $this->assertEquals(1, StockMovement::where('tipe', 'consignment_in')->count());
        $this->assertEquals(1, ConsignmentReceiving::count()); // tidak ada draft tersisa
    }

    /** storeAndComplete gagal saat produk punya sesi terbuka: rollback total, tidak ada draft. */
    public function test_store_and_complete_rolls_back_when_open_session(): void
    {
        // Sesi pertama normal: completed, sisa titipan 5 (belum laku)
        $this->createCompletedReceiving(5);
        $this->assertEquals(5, $this->product->storeRecord($this->storeA->uid)->stok);

        $this->actingAs($this->admin);
        $this->bindStore();

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'tanggal_terima' => now()->toDateString(),
            'tanggal_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => 3,
                'harga_beli' => 8000,
            ]],
        ]);
        $req->setUserResolver(fn () => $this->admin);

        $this->expectException(ValidationException::class);
        $this->service()->storeAndComplete($req);

        // Rollback: tidak ada receiving baru, stok tidak berubah
        $this->assertEquals(1, ConsignmentReceiving::count());
        $this->assertEquals(5, $this->product->storeRecord($this->storeA->uid)->stok);
        $this->assertEquals(1, StockMovement::where('tipe', 'consignment_in')->count());
    }
}
