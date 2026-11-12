<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\StoreRemittance;
use App\Models\User;
use App\Services\LedgerPostingService;
use App\Services\SaleService;
use App\Services\StockTransferService;
use App\Support\StoreContext;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\StoreSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class InternalConsignmentAndRemittanceTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Store $centralStore;
    protected Store $branchStore;
    protected Product $product;
    protected CashAccount $branchCashAccount;
    protected CashAccount $centralBankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolePermissionSeeder::class,
            ChartOfAccountSeeder::class,
            TransactionCoaMappingSeeder::class,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->centralStore = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Gudang Pusat',
            'is_central' => true,
            'is_active' => true,
        ]);

        $this->branchStore = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Toko Cabang Karanganyar',
            'is_central' => false,
            'is_active' => true,
        ]);

        $this->admin->stores()->attach([$this->centralStore->uid, $this->branchStore->uid]);

        config(['multistore.enabled' => true]);
        (new StoreSeeder())->seed($this->centralStore);
        (new StoreSeeder())->seed($this->branchStore);
        app()->forgetInstance(StoreContext::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->product = Product::create([
            'nama' => 'Kemeja Batik Premium',
            'harga_beli' => 70000,
            'harga_jual' => 120000,
            'harga_beli_avg' => 70000,
            'stok' => 100,
        ]);

        $centralPs = ProductStore::withoutGlobalScope('store')->firstOrCreate(
            ['store_uid' => $this->centralStore->uid, 'product_uid' => $this->product->uid],
            ['stok' => 100, 'harga_beli' => 70000, 'harga_jual' => 120000]
        );
        $centralPs->update(['stok' => 100]);

        $this->branchCashAccount = CashAccount::withoutGlobalScope('store')
            ->where('store_uid', $this->branchStore->uid)
            ->where('tipe', 'cash')
            ->first() ?? CashAccount::create([
                'store_uid' => $this->branchStore->uid,
                'nama' => 'Kas Toko Cabang',
                'tipe' => 'cash',
                'saldo' => 5000000,
            ]);

        $this->centralBankAccount = CashAccount::withoutGlobalScope('store')
            ->where('store_uid', $this->centralStore->uid)
            ->where('tipe', 'bank')
            ->first() ?? CashAccount::create([
                'store_uid' => $this->centralStore->uid,
                'nama' => 'Bank BCA Pusat',
                'tipe' => 'bank',
                'saldo' => 10000000,
            ]);
    }

    public function test_internal_consignment_transfer_is_off_book_and_syncs_latest_price(): void
    {
        $this->actingAs($this->admin);

        // 1. Central creates draft transfer with tipe_transfer = konsinyasi_internal
        $createPayload = [
            'store_uid_destination' => $this->branchStore->uid,
            'tipe_transfer' => 'konsinyasi_internal',
            'catatan' => 'Suplai konsinyasi internal',
            'items' => [
                [
                    'product_uid' => $this->product->uid,
                    'kuantitas' => 10,
                    'tipe_komisi' => 'fixed',
                    'nilai_komisi' => 20000,
                ],
            ],
        ];

        $response = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', $createPayload);

        $response->assertStatus(201);
        $transferUid = $response->json('data.uid');

        $transfer = StockTransfer::findOrFail($transferUid);
        $this->assertEquals('konsinyasi_internal', $transfer->tipe_transfer);
        $item = $transfer->items()->first();
        // Cut revenue: harga_jual = 120,000, harga_pasok = 120,000 - 20,000 = 100,000
        $this->assertEquals(100000, (float) $item->harga_pasok_pusat);
        $this->assertEquals(120000, (float) $item->harga_jual_pusat);

        // 2. Finalize transfer out from Central
        $finalizeRes = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/finalize");
        $finalizeRes->assertStatus(200);

        // Check NO GL rows created for transfer_out (off-book)
        $glCountOut = GeneralLedger::where('reference_type', 'stock_movement')->count();
        $this->assertEquals(0, $glCountOut, 'Transfer out konsinyasi internal tidak boleh menghasilkan jurnal GL.');

        // 3. Receive at branch
        $receiveRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson("/api/v1/inventory/stock-transfers/{$transferUid}/items/{$item->uid}/receive", [
                'status' => 'received',
                'kuantitas_diterima' => 10,
            ]);
        $receiveRes->assertStatus(200);

        // Check branch ProductStore has is_konsinyasi_internal = true & latest price synced
        $branchPs = ProductStore::withoutGlobalScope('store')
            ->where('store_uid', $this->branchStore->uid)
            ->where('product_uid', $this->product->uid)
            ->first();

        $this->assertNotNull($branchPs);
        $this->assertTrue((bool) $branchPs->is_konsinyasi_internal);
        $this->assertEquals(100000, $branchPs->harga_beli);
        $this->assertEquals(120000, $branchPs->harga_jual);
        $this->assertEquals(10, (float) $branchPs->stok);

        // Check NO GL rows created for transfer_in either (off-book)
        $glCountIn = GeneralLedger::where('reference_type', 'stock_movement')->count();
        $this->assertEquals(0, $glCountIn, 'Transfer in konsinyasi internal tidak boleh menghasilkan jurnal GL.');
    }

    public function test_branch_sale_of_internal_consignment_posts_payable_and_fee_without_cogs(): void
    {
        $this->actingAs($this->admin);

        // Setup branch product store as internal consignment
        $branchPs = ProductStore::withoutGlobalScope('store')->firstOrCreate(
            ['store_uid' => $this->branchStore->uid, 'product_uid' => $this->product->uid],
            [
                'stok' => 10,
                'harga_beli' => 75000,
                'harga_jual' => 125000,
                'is_konsinyasi_internal' => true,
            ]
        );
        $branchPs->update([
            'stok' => 10,
            'harga_beli' => 75000,
            'harga_jual' => 125000,
            'is_konsinyasi_internal' => true,
        ]);

        // Branch POS Sale: 2 pcs
        $salePayload = [
            'items' => [
                [
                    'product_uid' => $this->product->uid,
                    'quantity' => 2,
                ],
            ],
            'metode_pembayaran' => 'cash',
            'cash_received' => 250000,
        ];

        $saleRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/transactions', $salePayload);

        $saleRes->assertStatus(201);
        $saleUid = $saleRes->json('data.uid');

        $sale = Sale::withoutGlobalScope('store')->with('items')->findOrFail($saleUid);
        $saleItem = $sale->items->first();

        $this->assertTrue((bool) $saleItem->is_konsinyasi_internal);
        $this->assertEquals(75000, (float) $saleItem->harga_pasok);
        // Fee = 250.000 - (2 * 75.000) = 100.000
        $this->assertEquals(100000, (float) $saleItem->fee_komisi_toko);
        $this->assertEquals('unsettled', $saleItem->remittance_status);

        // Check GL entries for branch sale
        $glLines = GeneralLedger::where('reference_type', 'sale')
            ->where('reference_uid', $saleUid)
            ->get();

        $coaHutangPusat = ChartOfAccount::where('kode', '2-1180')->first();
        $coaKomisiToko = ChartOfAccount::where('kode', '4-1300')->first();
        $coaKas = ChartOfAccount::where('kode', '1-1100')->first();
        $coaHpp = ChartOfAccount::where('kode', '5-1100')->first();
        $coaPersediaan = ChartOfAccount::where('kode', '1-1400')->first();

        // 1. Kas (Dr) 250.000
        $kasLine = $glLines->where('chart_of_account_uid', $coaKas->uid)->first();
        $this->assertNotNull($kasLine);
        $this->assertEquals(250000, (float) $kasLine->debit);

        // 2. Hutang Titipan Kas Pusat (Cr) 150.000 (2 * 75.000)
        $hutangLine = $glLines->where('chart_of_account_uid', $coaHutangPusat->uid)->first();
        $this->assertNotNull($hutangLine, 'Jurnal Hutang Titipan Kas Pusat (2-1180) harus ada.');
        $this->assertEquals(150000, (float) $hutangLine->credit);

        // 3. Pendapatan Komisi Toko (Cr) 100.000
        $komisiLine = $glLines->where('chart_of_account_uid', $coaKomisiToko->uid)->first();
        $this->assertNotNull($komisiLine, 'Jurnal Pendapatan Komisi Toko (4-1300) harus ada.');
        $this->assertEquals(100000, (float) $komisiLine->credit);

        // 4. HPP & Persediaan must NOT be debited/credited for internal consignment
        $hppLine = $glLines->where('chart_of_account_uid', $coaHpp->uid)->first();
        $this->assertNull($hppLine, 'HPP tidak boleh muncul pada penjualan konsinyasi internal off-book.');

        $persediaanLine = $glLines->where('chart_of_account_uid', $coaPersediaan->uid)->first();
        $this->assertNull($persediaanLine, 'Persediaan tidak boleh dikredit pada penjualan konsinyasi internal off-book.');
    }

    public function test_unsettled_and_store_remittance_lifecycle(): void
    {
        $this->actingAs($this->admin);

        // Create 2 unsettled sale items
        $sale = Sale::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->branchStore->uid,
            'nomor_transaksi' => 'TRX-TEST-001',
            'total_harga' => 250000,
            'subtotal' => 250000,
            'cash_amount' => 250000,
            'status' => 'completed',
        ]);

        SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik 1',
            'harga_satuan' => 125000,
            'harga_beli' => 75000,
            'kuantitas' => 2,
            'subtotal' => 250000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 75000,
            'fee_komisi_toko' => 100000,
            'remittance_status' => 'unsettled',
        ]);

        // 1. GET /api/v1/store-remittances/unsettled
        $unsettledRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/unsettled');

        $unsettledRes->assertStatus(200);
        $unsettledRes->assertJsonPath('data.total_omzet', 250000);
        $unsettledRes->assertJsonPath('data.total_wajib_setor', 150000);
        $unsettledRes->assertJsonPath('data.total_fee_komisi', 100000);
        $unsettledRes->assertJsonPath('data.items_count', 1);

        // 2. Submit Remittance from Branch
        $remitPayload = [
            'cash_account_source_uid' => $this->branchCashAccount->uid,
            'cash_account_dest_uid' => $this->centralBankAccount->uid,
            'nominal_disetor' => 150000,
            'catatan' => 'Setoran omzet konsinyasi',
        ];

        $createRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', $remitPayload);

        $createRes->assertStatus(201);
        $remittanceUid = $createRes->json('data.uid');

        $remittance = StoreRemittance::findOrFail($remittanceUid);
        $this->assertEquals('pending', $remittance->status);
        $this->assertEquals(150000, (float) $remittance->nominal_disetor);

        // Sale item status should become pending_remittance
        $item = SaleItem::withoutGlobalScope('store')->where('sale_uid', $sale->uid)->first();
        $this->assertEquals('pending_remittance', $item->remittance_status);
        $this->assertEquals($remittanceUid, $item->store_remittance_uid);

        // 3. Verify by Central Admin
        $verifyRes = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson("/api/v1/store-remittances/{$remittanceUid}/verify");

        $verifyRes->assertStatus(200);
        $remittance->refresh();
        $this->assertEquals('verified', $remittance->status);

        // 3b. Test GET index & show
        $indexRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances');
        $indexRes->assertStatus(200);
        $this->assertNotEmpty($indexRes->json('data'));
        $this->assertNotNull($indexRes->json('data.0.user.name'));
        $this->assertNotNull($indexRes->json('data.0.user.nama'));

        $showRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson("/api/v1/store-remittances/{$remittanceUid}");
        $showRes->assertStatus(200);
        $this->assertEquals($remittanceUid, $showRes->json('data.uid'));

        // 3c. Verify CashLedger entries created for remittance
        $branchOutflow = \App\Models\CashLedger::withoutGlobalScope('store')
            ->where('store_uid', $this->branchStore->uid)
            ->where('tipe', 'transfer')
            ->where('kategori', 'remittance')
            ->first();
        $this->assertNotNull($branchOutflow);
        $this->assertEquals(-150000, $branchOutflow->amount);
        $this->assertEquals($remittanceUid, $branchOutflow->store_remittance_uid);

        $centralInflow = \App\Models\CashLedger::withoutGlobalScope('store')
            ->where('store_uid', $this->centralStore->uid)
            ->where('tipe', 'transfer')
            ->where('kategori', 'remittance')
            ->first();
        $this->assertNotNull($centralInflow);
        $this->assertEquals(150000, $centralInflow->amount);
        $this->assertEquals($remittanceUid, $centralInflow->store_remittance_uid);

        $item->refresh();
        $this->assertEquals('remitted', $item->remittance_status);

        // 4. Verify GL entries created for remittance
        $glRemit = GeneralLedger::withoutGlobalScope('store')
            ->where('reference_type', 'store_remittance')
            ->where('reference_uid', $remittanceUid)
            ->get();

        $coaHutangPusat = ChartOfAccount::where('kode', '2-1180')->first();
        $coaKasCabang = ChartOfAccount::where('kode', '1-1100')->first();
        $coaBankPusat = ChartOfAccount::where('kode', '1-1200')->first();
        $coaPendapatanPusat = ChartOfAccount::where('kode', '4-1100')->first();

        // Cabang: Dr 2-1180 (150.000) / Cr 1-1100 (150.000)
        $branchDr = $glRemit->where('store_uid', $this->branchStore->uid)
            ->where('chart_of_account_uid', $coaHutangPusat->uid)->first();
        $this->assertNotNull($branchDr);
        $this->assertEquals(150000, (float) $branchDr->debit);

        $branchCr = $glRemit->where('store_uid', $this->branchStore->uid)
            ->where('chart_of_account_uid', $coaKasCabang->uid)->first();
        $this->assertNotNull($branchCr);
        $this->assertEquals(150000, (float) $branchCr->credit);

        // Pusat: Dr 1-1200 (150.000) / Cr 4-1100 (150.000)
        $centralDr = $glRemit->where('store_uid', $this->centralStore->uid)
            ->where('chart_of_account_uid', $coaBankPusat->uid)->first();
        $this->assertNotNull($centralDr);
        $this->assertEquals(150000, (float) $centralDr->debit);

        $centralCr = $glRemit->where('store_uid', $this->centralStore->uid)
            ->where('chart_of_account_uid', $coaPendapatanPusat->uid)->first();
        $this->assertNotNull($centralCr);
        $this->assertEquals(150000, (float) $centralCr->credit);
    }

    public function test_rejection_resets_sale_items_to_unsettled(): void
    {
        $this->actingAs($this->admin);

        $sale = Sale::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->branchStore->uid,
            'nomor_transaksi' => 'TRX-TEST-002',
            'total_harga' => 125000,
            'subtotal' => 125000,
            'cash_amount' => 125000,
            'status' => 'completed',
        ]);

        $item = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik 2',
            'harga_satuan' => 125000,
            'harga_beli' => 75000,
            'kuantitas' => 1,
            'subtotal' => 125000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 75000,
            'fee_komisi_toko' => 50000,
            'remittance_status' => 'unsettled',
        ]);

        $createRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', [
                'cash_account_source_uid' => $this->branchCashAccount->uid,
                'cash_account_dest_uid' => $this->centralBankAccount->uid,
                'nominal_disetor' => 75000,
            ]);

        $createRes->assertStatus(201);
        $remittanceUid = $createRes->json('data.uid');

        // Central rejects remittance
        $rejectRes = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson("/api/v1/store-remittances/{$remittanceUid}/reject", [
                'alasan' => 'Bukti transfer tidak terbaca',
            ]);

        $rejectRes->assertStatus(200);

        $remittance = StoreRemittance::findOrFail($remittanceUid);
        $this->assertEquals('rejected', $remittance->status);
        $this->assertEquals('Bukti transfer tidak terbaca', $remittance->alasan_penolakan);

        $item->refresh();
        $this->assertEquals('unsettled', $item->remittance_status);
        $this->assertNull($item->store_remittance_uid);
    }

    public function test_remittance_defaults_to_kas_utama_and_respects_granular_permissions(): void
    {
        // 1. Create a branch staff user with only 'create_remittances' and 'view_remittances'
        $branchStaff = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Staf Cabang',
            'username' => 'staf_cabang',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $branchStaff->givePermissionTo(['view_remittances', 'create_remittances']);
        $branchStaff->stores()->attach([$this->branchStore->uid]);

        // Create an unsettled sale
        $sale = Sale::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->branchStore->uid,
            'nomor_transaksi' => 'TRX-DEFAULT-001',
            'total_harga' => 125000,
            'subtotal' => 125000,
            'cash_amount' => 125000,
            'status' => 'completed',
        ]);
        SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik Kas Utama',
            'harga_satuan' => 125000,
            'harga_beli' => 75000,
            'kuantitas' => 1,
            'subtotal' => 125000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 75000,
            'fee_komisi_toko' => 50000,
            'remittance_status' => 'unsettled',
        ]);

        $this->actingAs($branchStaff);

        // Submit without cash_account_source_uid and cash_account_dest_uid
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', [
                'nominal_disetor' => 75000,
                'catatan' => 'Auto Kas Utama',
            ]);

        $res->assertStatus(201);
        $remit = StoreRemittance::findOrFail($res->json('data.uid'));

        // Verify source is branch's Kas Utama from AppSetting
        $expectedBranchMain = \App\Models\AppSetting::withoutGlobalScope('store')
            ->where('store_uid', $this->branchStore->uid)
            ->where('key', \App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID)
            ->value('value');
        $this->assertEquals($expectedBranchMain, $remit->cash_account_source_uid);

        // Verify dest is central's Kas Utama from AppSetting
        $expectedCentralMain = \App\Models\AppSetting::withoutGlobalScope('store')
            ->where('store_uid', $this->centralStore->uid)
            ->where('key', \App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID)
            ->value('value');
        $this->assertEquals($expectedCentralMain, $remit->cash_account_dest_uid);

        // Branch staff cannot verify (lacks verify_remittances permission)
        $verifyRes = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson("/api/v1/store-remittances/{$remit->uid}/verify");
        $verifyRes->assertStatus(403);
    }

    public function test_unsettled_items_and_consignment_stock_endpoints(): void
    {
        $this->actingAs($this->admin);

        // 1. Create internal consignment stock in branch
        $ps = \App\Models\ProductStore::withoutGlobalScope('store')
            ->where('store_uid', $this->branchStore->uid)
            ->where('product_uid', $this->product->uid)
            ->first();
        $ps->update([
            'is_konsinyasi_internal' => true,
            'stok' => 25,
        ]);

        // Create an unsettled sale
        $sale = Sale::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->branchStore->uid,
            'nomor_transaksi' => 'TRX-UNSETTLED-001',
            'total_harga' => 125000,
            'subtotal' => 125000,
            'cash_amount' => 125000,
            'status' => 'completed',
        ]);
        SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik Unsettled',
            'harga_satuan' => 125000,
            'harga_beli' => 75000,
            'kuantitas' => 2,
            'subtotal' => 250000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 75000,
            'fee_komisi_toko' => 50000,
            'remittance_status' => 'unsettled',
        ]);

        // Test GET /unsettled-items
        $resItems = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/unsettled-items');
        $resItems->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, count($resItems->json('data')));
        $this->assertNotNull($resItems->json('meta.total'));
        $this->assertNotNull($resItems->json('data.0.sale.tanggal_transaksi'));
        $this->assertNotNull($resItems->json('data.0.sale.created_at'));

        // Test alias GET /unsettle-items
        $resAlias = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/unsettle-items');
        $resAlias->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, count($resAlias->json('data')));

        // Test GET /consignment-stock
        $resStock = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/consignment-stock');
        $resStock->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, count($resStock->json('data')));
        $this->assertNotNull($resStock->json('meta.total'));

        // Test non-UUID does not hit show and trigger 500
        $resNotFound = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/non-existent-endpoint');
        $resNotFound->assertStatus(404);
    }

    public function test_stock_transfer_price_validation_and_accessors(): void
    {
        $this->actingAs($this->admin);

        // Validation: user only sends product_uid, kuantitas, tipe_komisi, nilai_komisi
        $validPayload = [
            'store_uid_destination' => $this->branchStore->uid,
            'tipe_transfer' => 'konsinyasi_internal',
            'items' => [
                [
                    'product_uid' => $this->product->uid,
                    'kuantitas' => 5,
                    'tipe_komisi' => 'percentage',
                    'nilai_komisi' => 20, // 20% commission on 120,000 = 24,000
                ],
            ],
        ];

        $resValid = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', $validPayload);
        $resValid->assertStatus(201);

        $transferItem = \App\Models\StockTransferItem::where('product_uid', $this->product->uid)
            ->latest('created_at')
            ->first();

        // Cut revenue mode by default:
        // Harga Jual Cabang = 120,000
        // Harga Beli Cabang (Wajib Setor) = 120,000 - 24,000 = 96,000
        // Laba Cabang = 24,000
        $this->assertEquals(96000, $transferItem->harga_beli_cabang);
        $this->assertEquals(120000, $transferItem->harga_jual_cabang);
        $this->assertEquals(24000, $transferItem->laba_cabang);
    }

    public function test_automatic_consignment_commission_calculation(): void
    {
        $this->actingAs($this->admin);

        // Product base selling price = 120,000

        // 1. Default Commission = 0 (Cut Revenue mode)
        \App\Models\AppSetting::setValue(\App\Models\AppSetting::CONSIGNMENT_COMMISSION_MODE, 'cut_revenue');

        $resDef = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $this->branchStore->uid,
                'tipe_transfer' => 'konsinyasi_internal',
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 1,
                        'nilai_komisi' => 0,
                    ],
                ],
            ]);
        $resDef->assertStatus(201);
        $itemDef = \App\Models\StockTransferItem::where('stock_transfer_uid', $resDef->json('data.uid'))->first();
        $this->assertEquals(120000, $itemDef->harga_jual_cabang);
        $this->assertEquals(120000, $itemDef->harga_beli_cabang);
        $this->assertEquals(0, $itemDef->laba_cabang);

        // 2. Cut Revenue Mode: 10% commission
        $resCutPct = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $this->branchStore->uid,
                'tipe_transfer' => 'konsinyasi_internal',
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 1,
                        'tipe_komisi' => 'percentage',
                        'nilai_komisi' => 10, // 10% of 120,000 = 12,000
                    ],
                ],
            ]);
        $resCutPct->assertStatus(201);
        $itemCutPct = \App\Models\StockTransferItem::where('stock_transfer_uid', $resCutPct->json('data.uid'))->first();
        $this->assertEquals(120000, $itemCutPct->harga_jual_cabang);
        $this->assertEquals(108000, $itemCutPct->harga_beli_cabang); // 120k - 12k
        $this->assertEquals(12000, $itemCutPct->laba_cabang);

        // 3. Markup Price Mode: 10% commission
        \App\Models\AppSetting::setValue(\App\Models\AppSetting::CONSIGNMENT_COMMISSION_MODE, 'markup_price');

        $resMarkupPct = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $this->branchStore->uid,
                'tipe_transfer' => 'konsinyasi_internal',
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 1,
                        'tipe_komisi' => 'percentage',
                        'nilai_komisi' => 10, // 10% of 120,000 = 12,000
                    ],
                ],
            ]);
        $resMarkupPct->assertStatus(201);
        $itemMarkupPct = \App\Models\StockTransferItem::where('stock_transfer_uid', $resMarkupPct->json('data.uid'))->first();
        $this->assertEquals(132000, $itemMarkupPct->harga_jual_cabang); // 120k + 12k
        $this->assertEquals(120000, $itemMarkupPct->harga_beli_cabang); // 120k
        $this->assertEquals(12000, $itemMarkupPct->laba_cabang);

        // 4. Markup Price Mode: Fixed nominal Rp 15,000
        $resMarkupFix = $this->withHeader('X-Store-UID', $this->centralStore->uid)
            ->postJson('/api/v1/inventory/stock-transfers', [
                'store_uid_destination' => $this->branchStore->uid,
                'tipe_transfer' => 'konsinyasi_internal',
                'items' => [
                    [
                        'product_uid' => $this->product->uid,
                        'kuantitas' => 1,
                        'tipe_komisi' => 'fixed',
                        'nilai_komisi' => 15000,
                    ],
                ],
            ]);
        $resMarkupFix->assertStatus(201);
        $itemMarkupFix = \App\Models\StockTransferItem::where('stock_transfer_uid', $resMarkupFix->json('data.uid'))->first();
        $this->assertEquals(135000, $itemMarkupFix->harga_jual_cabang); // 120k + 15k
        $this->assertEquals(120000, $itemMarkupFix->harga_beli_cabang); // 120k
        $this->assertEquals(15000, $itemMarkupFix->laba_cabang);
    }

    public function test_remittance_with_selected_items_leaves_unselected_unsettled(): void
    {
        $this->actingAs($this->admin);

        $sale = Sale::create([
            'store_uid' => $this->branchStore->uid,
            'user_uid' => $this->admin->uid,
            'nomor_transaksi' => 'TRX-SEL-001',
            'subtotal' => 250000,
            'pajak' => 0,
            'diskon' => 0,
            'total' => 250000,
            'payment_method' => 'cash',
            'cash_amount' => 250000,
            'status' => 'completed',
        ]);

        $item1 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik Motif A',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        $item2 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik Motif B',
            'harga_satuan' => 150000,
            'harga_beli' => 90000,
            'kuantitas' => 1,
            'subtotal' => 150000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 90000,
            'fee_komisi_toko' => 60000,
            'remittance_status' => 'unsettled',
        ]);

        // Branch submits remittance ONLY for item 1
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', [
                'sale_item_uids' => [$item1->uid],
                'cash_account_source_uid' => $this->branchCashAccount->uid,
                'cash_account_dest_uid' => $this->centralBankAccount->uid,
                'nominal_disetor' => 60000,
                'catatan' => 'Setor Item 1 Saja',
            ]);

        $res->assertStatus(201);
        $remittanceUid = $res->json('data.uid');
        $remittance = StoreRemittance::findOrFail($remittanceUid);

        $this->assertEquals(100000, (float) $remittance->total_omzet);
        $this->assertEquals(60000, (float) $remittance->total_wajib_setor);
        $this->assertEquals(60000, (float) $remittance->nominal_disetor);
        $this->assertEquals(40000, (float) $remittance->total_fee_komisi);

        // Check item 1 became pending_remittance
        $item1->refresh();
        $this->assertEquals('pending_remittance', $item1->remittance_status);
        $this->assertEquals($remittanceUid, $item1->store_remittance_uid);

        // Check item 2 remains unsettled without remittance UID
        $item2->refresh();
        $this->assertEquals('unsettled', $item2->remittance_status);
        $this->assertNull($item2->store_remittance_uid);

        // Query unsettled summary again -> only item 2 remains
        $unsettledRes = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->getJson('/api/v1/store-remittances/unsettled');
        $unsettledRes->assertStatus(200);
        $unsettledRes->assertJsonPath('data.total_wajib_setor', 90000);
        $unsettledRes->assertJsonPath('data.items_count', 1);
    }

    public function test_remittance_with_selected_items_via_multipart_form_data(): void
    {
        $this->actingAs($this->admin);

        $sale = Sale::create([
            'store_uid' => $this->branchStore->uid,
            'user_uid' => $this->admin->uid,
            'nomor_transaksi' => 'TRX-MULTIPART-001',
            'subtotal' => 200000,
            'pajak' => 0,
            'diskon' => 0,
            'total' => 200000,
            'payment_method' => 'cash',
            'cash_amount' => 200000,
            'status' => 'completed',
        ]);

        $item1 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Item Multipart 1',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        $item2 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Item Multipart 2',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        $file = \Illuminate\Http\UploadedFile::fake()->create('bukti.jpg', 100, 'image/jpeg');

        // Testing multipart/form-data with PHP array notation: sale_item_uids[]
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->post('/api/v1/store-remittances', [
                'sale_item_uids' => [$item1->uid],
                'cash_account_source_uid' => $this->branchCashAccount->uid,
                'cash_account_dest_uid' => $this->centralBankAccount->uid,
                'nominal_disetor' => 60000,
                'bukti_transfer' => $file,
                'catatan' => 'Setoran via FormData',
            ]);

        $res->assertStatus(201);
        $remit = StoreRemittance::findOrFail($res->json('data.uid'));
        $this->assertEquals(60000, (float) $remit->nominal_disetor);
        $this->assertNotNull($remit->bukti_transfer_url);

        $item1->refresh();
        $this->assertEquals('pending_remittance', $item1->remittance_status);
        $item2->refresh();
        $this->assertEquals('unsettled', $item2->remittance_status);
    }

    public function test_remittance_with_selected_items_as_comma_separated_string(): void
    {
        $this->actingAs($this->admin);

        $sale = Sale::create([
            'store_uid' => $this->branchStore->uid,
            'user_uid' => $this->admin->uid,
            'nomor_transaksi' => 'TRX-STRING-001',
            'subtotal' => 200000,
            'pajak' => 0,
            'diskon' => 0,
            'total' => 200000,
            'payment_method' => 'cash',
            'cash_amount' => 200000,
            'status' => 'completed',
        ]);

        $item1 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Item Str 1',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        $item2 = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Item Str 2',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        // Submit sale_item_uids as a comma-separated string in FormData (without nominal_disetor)
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->post('/api/v1/store-remittances', [
                'sale_item_uids' => "{$item1->uid}, {$item2->uid}",
                'cash_account_source_uid' => $this->branchCashAccount->uid,
                'cash_account_dest_uid' => $this->centralBankAccount->uid,
            ]);

        $res->assertStatus(201);
        $remit = StoreRemittance::findOrFail($res->json('data.uid'));
        $this->assertEquals(120000, (float) $remit->total_wajib_setor);
        $this->assertEquals(120000, (float) $remit->nominal_disetor);

        $item1->refresh();
        $item2->refresh();
        $this->assertEquals('pending_remittance', $item1->remittance_status);
        $this->assertEquals('pending_remittance', $item2->remittance_status);
    }

    public function test_remittance_fails_when_nominal_disetor_does_not_match_selected_items(): void
    {
        $this->actingAs($this->admin);

        $sale = Sale::create([
            'store_uid' => $this->branchStore->uid,
            'user_uid' => $this->admin->uid,
            'nomor_transaksi' => 'TRX-SEL-002',
            'subtotal' => 100000,
            'pajak' => 0,
            'diskon' => 0,
            'total' => 100000,
            'payment_method' => 'cash',
            'cash_amount' => 100000,
            'status' => 'completed',
        ]);

        $item = SaleItem::create([
            'sale_uid' => $sale->uid,
            'store_uid' => $this->branchStore->uid,
            'product_uid' => $this->product->uid,
            'nama_produk' => 'Batik C',
            'harga_satuan' => 100000,
            'harga_beli' => 60000,
            'kuantitas' => 1,
            'subtotal' => 100000,
            'is_konsinyasi_internal' => true,
            'harga_pasok' => 60000,
            'fee_komisi_toko' => 40000,
            'remittance_status' => 'unsettled',
        ]);

        // Submit with different nominal_disetor (e.g. 50000 instead of 60000)
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', [
                'sale_item_uids' => [$item->uid],
                'nominal_disetor' => 50000,
            ]);

        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['nominal_disetor']);
    }

    public function test_remittance_fails_when_selected_items_invalid_or_already_remitted(): void
    {
        $this->actingAs($this->admin);

        $fakeUuid = (string) \Illuminate\Support\Str::uuid();

        // Submit with non-existent item UUID
        $res = $this->withHeader('X-Store-UID', $this->branchStore->uid)
            ->postJson('/api/v1/store-remittances', [
                'sale_item_uids' => [$fakeUuid],
            ]);

        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['sale_item_uids']);
    }
}
