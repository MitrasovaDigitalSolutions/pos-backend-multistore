<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\User;
use App\Services\LedgerPostingService;
use App\Services\Reports\BalanceSheetService;
use App\Services\StockTransferService;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockTransferGlTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Store $storeA;
    protected Store $storeB;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true]);
        $this->storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true]);

        // Per-store COA tree + mappings (incl. movement_intransit) like a fresh production store.
        // Must run with multistore enabled so the BelongsToStore scope keeps each
        // store's seed from overwriting the other's store_uid.
        config(['multistore.enabled' => true]);
        (new StoreSeeder())->seed($this->storeA);
        (new StoreSeeder())->seed($this->storeB);
        config(['multistore.enabled' => false]);
        app()->forgetInstance(StoreContext::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->product = Product::create([
            'nama' => 'Produk Tes',
            'harga_beli' => 10000,
            'harga_jual' => 15000,
            'harga_beli_avg' => 10000,
            'stok' => 10,
        ]);

        foreach ([$this->storeA, $this->storeB] as $store) {
            $rec = $this->product->storeRecordOrCreate($store->uid);
            $rec->stok = $store->is($this->storeA) ? 10 : 0;
            $rec->harga_beli_avg = 10000;
            $rec->save();
        }
    }

    private function bindStore(Store $store): void
    {
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
    }

    private function service(): StockTransferService
    {
        return app(StockTransferService::class);
    }

    private function coaUid(string $kode): string
    {
        return ChartOfAccount::where('kode', $kode)->firstOrFail()->uid;
    }

    private function assertGlBalanced(string $movementUid, string $storeUid): void
    {
        $rows = GeneralLedger::where('reference_type', 'stock_movement')
            ->where('reference_uid', $movementUid)
            ->get();
        $this->assertCount(2, $rows);
        $this->assertEqualsWithDelta($rows->sum('debit'), $rows->sum('credit'), 0.01);
        foreach ($rows as $row) {
            $this->assertEquals($storeUid, $row->store_uid);
        }
    }

    /** Full transfer lifecycle posts balanced in-transit + loss GL entries per store. */
    public function test_transfer_flow_posts_balanced_gl(): void
    {
        $this->actingAs($this->admin);

        // 1. Draft (source = store A)
        $this->bindStore($this->storeA);
        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'catatan' => 'transfer tes',
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);

        $transfer = StockTransfer::first();
        $this->assertNotNull($transfer);
        $item = $transfer->items()->first();
        $this->assertNotNull($item);

        // 2. Finalize: transfer_out -10 @A -> Dr 1-1350 / Cr 1-1300
        $this->service()->finalize($transfer);
        $this->assertEquals(0, $this->product->storeRecord($this->storeA->uid)->stok);

        $out = StockMovement::where('tipe', 'transfer_out')->firstOrFail();
        $this->assertGlBalanced($out->uid, $this->storeA->uid);
        $glOut = GeneralLedger::where('reference_type', 'stock_movement')->where('reference_uid', $out->uid)->get();
        $this->assertEquals(100000, $glOut->sum('debit'));
        $this->assertTrue($glOut->contains(fn ($r) => $r->chart_of_account_uid === $this->coaUid('1-1350') && $r->debit > 0));
        $this->assertTrue($glOut->contains(fn ($r) => $r->chart_of_account_uid === $this->coaUid('1-1300') && $r->credit > 0));
        foreach ($glOut as $row) {
            $this->assertStringContainsString($transfer->nomor_transfer, $row->description);
        }

        // 3. Receive partial (dest B): diterima 8 -> Dr 1-1300 / Cr 1-1350 @B
        $this->bindStore($this->storeB);
        $this->service()->receiveItem($transfer, $item, [
            'status' => 'received',
            'kuantitas_diterima' => 8,
            'jenis_selisih' => 'rusak',
        ]);
        $this->assertEquals('retur', $transfer->fresh()->status);
        $this->assertEquals(8, $this->product->storeRecord($this->storeB->uid)->stok);

        $inB = StockMovement::where('tipe', 'transfer_in')->where('store_uid', $this->storeB->uid)->firstOrFail();
        $this->assertGlBalanced($inB->uid, $this->storeB->uid);
        $glIn = GeneralLedger::where('reference_type', 'stock_movement')->where('reference_uid', $inB->uid)->get();
        $this->assertEquals(80000, $glIn->sum('debit'));
        $this->assertTrue($glIn->contains(fn ($r) => $r->chart_of_account_uid === $this->coaUid('1-1300') && $r->debit > 0));

        // 4. Return 1 of 2 missing (source A): transfer_in +1 and transfer_loss -1
        $this->bindStore($this->storeA);
        $this->service()->returnItem($transfer, $item, ['kuantitas_return' => 1]);
        $this->assertEquals('finished', $transfer->fresh()->status);
        $this->assertEquals(1, $this->product->storeRecord($this->storeA->uid)->stok);

        $inA = StockMovement::where('tipe', 'transfer_in')->where('store_uid', $this->storeA->uid)->firstOrFail();
        $this->assertGlBalanced($inA->uid, $this->storeA->uid);

        $loss = StockMovement::where('tipe', 'transfer_loss')->firstOrFail();
        $this->assertEquals(-1, $loss->kuantitas);
        $this->assertGlBalanced($loss->uid, $this->storeA->uid);
        $glLoss = GeneralLedger::where('reference_type', 'stock_movement')->where('reference_uid', $loss->uid)->get();
        $this->assertEquals(10000, $glLoss->sum('debit'));
        $this->assertTrue($glLoss->contains(fn ($r) => $r->chart_of_account_uid === $this->coaUid('5-1900') && $r->debit > 0));
        $this->assertTrue($glLoss->contains(fn ($r) => $r->chart_of_account_uid === $this->coaUid('1-1350') && $r->credit > 0));

        // 5. Every store's ledger stays balanced overall.
        foreach ([$this->storeA->uid, $this->storeB->uid] as $uid) {
            $this->bindStore($uid === $this->storeA->uid ? $this->storeA : $this->storeB);
            $rows = GeneralLedger::get();
            $this->assertEqualsWithDelta($rows->sum('credit'), $rows->sum('debit'), 0.01, "store {$uid} balanced");
        }
    }

    /** Receive must reject a received qty that exceeds the shipped qty. */
    public function test_receive_cannot_exceed_shipped_quantity(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);

        $transfer = StockTransfer::first();
        $item = $transfer->items()->first();
        $this->service()->finalize($transfer);

        $this->bindStore($this->storeB);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Jumlah diterima tidak boleh melebihi jumlah dikirim.');
        $this->service()->receiveItem($transfer, $item, [
            'status' => 'received',
            'kuantitas_diterima' => 11,
        ]);
    }

    /** Regression: cancelling a draft must NOT inflate source stock (never decremented). */
    public function test_cancel_draft_does_not_inflate_stock(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $transfer = StockTransfer::firstOrFail();

        $this->service()->cancel($transfer);

        $this->assertEquals('cancelled', $transfer->fresh()->status);
        $this->assertEquals(10, $this->product->storeRecord($this->storeA->uid)->stok, 'Draft cancel must not add stock');
        $this->assertSame(0, StockMovement::count(), 'Draft cancel must not create stock movements');
    }

    /** In-transit stock (1-1350) drills down per store in print + API balance sheet. */
    public function test_balance_sheet_shows_in_transit_per_store(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $transfer = StockTransfer::firstOrFail();
        $this->service()->finalize($transfer);

        $request = Request::create('/api/balance-sheet', 'GET', ['as_of_date' => now()->toDateString()]);

        // Print payload: the 1-1350 row carries per-PAIR detail sub-rows (source ↔ dest).
        $data = app(BalanceSheetService::class)->getBalanceSheetData($request);
        $row = collect($data['assets'])->firstWhere('kode', '1-1350');
        $this->assertNotNull($row, '1-1350 must be listed in assets');
        $this->assertEquals(100000, $row['curr']);
        $this->assertCount(1, $row['detail']);
        $this->assertEquals('Toko A ↔ Toko B', $row['detail'][0]['store_name']);
        $this->assertEquals(100000, $row['detail'][0]['curr']);
        $this->assertEquals(0, $row['detail'][0]['prev']);

        // API payload: same per-pair detail via balanceSheet().
        $res = app(BalanceSheetService::class)->balanceSheet($request);
        $apiRow = collect($res->getData(true)['data']['assets']['items'])->firstWhere('kode', '1-1350');
        $this->assertNotNull($apiRow);
        $this->assertCount(1, $apiRow['detail']);
        $this->assertEquals('Toko A ↔ Toko B', $apiRow['detail'][0]['kategori']);
        $this->assertEquals(100000, $apiRow['detail'][0]['amount']);
    }

    /** Opposite directions (A→B and B→A) fold into ONE net pair row. */
    public function test_balance_sheet_nets_opposite_directions_into_one_pair_row(): void
    {
        $this->actingAs($this->admin);

        // A -> B: 10 x 10.000 = 100.000
        $this->bindStore($this->storeA);
        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $t1 = StockTransfer::where('store_uid_source', $this->storeA->uid)->firstOrFail();
        $this->service()->finalize($t1);

        // B -> A: receive full at B (stok 10), then send 2 back = 20.000
        $this->bindStore($this->storeB);
        $this->service()->receiveItem($t1, $t1->items()->first(), [
            'status' => 'received',
            'kuantitas_diterima' => 10,
        ]);
        $this->service()->create([
            'store_uid_destination' => $this->storeA->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 2]],
        ]);
        $t2 = StockTransfer::where('store_uid_source', $this->storeB->uid)->firstOrFail();
        $this->service()->finalize($t2);

        // Receive at A so the reverse direction posts Cr 1-1350 @A too.
        $this->bindStore($this->storeA);
        $this->service()->receiveItem($t2, $t2->items()->first(), [
            'status' => 'received',
            'kuantitas_diterima' => 2,
        ]);

        $request = Request::create('/api/balance-sheet', 'GET', ['as_of_date' => now()->toDateString()]);

        $this->bindStore($this->storeA);
        $data = app(BalanceSheetService::class)->getBalanceSheetData($request);
        $row = collect($data['assets'])->firstWhere('kode', '1-1350');
        $this->assertNotNull($row, '1-1350 must be listed in assets');
        $this->assertCount(1, $row['detail'], 'both directions must fold into one net pair row');
        $this->assertEquals('Toko A ↔ Toko B', $row['detail'][0]['store_name']);
        $this->assertEquals(80000, $row['detail'][0]['curr']); // 100.000 - 20.000

        // API payload keeps each leg's debit/credit visible inside the one pair row.
        $res = app(BalanceSheetService::class)->balanceSheet($request);
        $apiRow = collect($res->getData(true)['data']['assets']['items'])->firstWhere('kode', '1-1350');
        $this->assertNotNull($apiRow);
        $this->assertCount(1, $apiRow['detail']);
        $this->assertEquals('Toko A ↔ Toko B', $apiRow['detail'][0]['kategori']);
        $this->assertEquals(100000, $apiRow['detail'][0]['debit']); // leg A -> B
        $this->assertEquals(20000, $apiRow['detail'][0]['credit']); // leg B -> A
        $this->assertEquals(80000, $apiRow['detail'][0]['amount']);
    }

    /** A pair whose opposite routes have EQUAL value (sent 100.000, received 100.000)
     *  nets to zero but must stay visible (debit == credit) so the pair detail totals
     *  match the account header. Regression for the header-vs-detail mismatch report. */
    public function test_completed_transfer_stays_visible_in_detail(): void
    {
        $this->actingAs($this->admin);

        // A -> B: 10 x 10.000 = 100.000
        $this->bindStore($this->storeA);
        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $t1 = StockTransfer::where('store_uid_source', $this->storeA->uid)->firstOrFail();
        $this->service()->finalize($t1);

        // B -> A: same value 100.000 so the pair nets to exactly 0 from A's books.
        $this->bindStore($this->storeB);
        $this->service()->receiveItem($t1, $t1->items()->first(), [
            'status' => 'received',
            'kuantitas_diterima' => 10,
        ]);
        $this->service()->create([
            'store_uid_destination' => $this->storeA->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $t2 = StockTransfer::where('store_uid_source', $this->storeB->uid)->firstOrFail();
        $this->service()->finalize($t2);

        $this->bindStore($this->storeA);
        $this->service()->receiveItem($t2, $t2->items()->first(), [
            'status' => 'received',
            'kuantitas_diterima' => 10,
        ]);

        $res = app(BalanceSheetService::class)->balanceSheet(
            Request::create('/api/balance-sheet', 'GET', ['as_of_date' => now()->toDateString()])
        );
        $apiRow = collect($res->getData(true)['data']['assets']['items'])->firstWhere('kode', '1-1350');
        $this->assertNotNull($apiRow);
        $this->assertCount(1, $apiRow['detail'], 'fully completed transfer must stay in detail');
        $this->assertEquals('Toko A ↔ Toko B', $apiRow['detail'][0]['kategori']);
        $this->assertEquals(100000, $apiRow['detail'][0]['debit']);
        $this->assertEquals(100000, $apiRow['detail'][0]['credit']);
        $this->assertEquals(0, $apiRow['detail'][0]['amount']);
        $this->assertEqualsWithDelta($apiRow['debit'], array_sum(array_column($apiRow['detail'], 'debit')), 0.01);
        $this->assertEqualsWithDelta($apiRow['credit'], array_sum(array_column($apiRow['detail'], 'credit')), 0.01);

        // Print path: the net-zero pair means 1-1350 has no balance to print, so the
        // row is omitted entirely (kept clean instead of a 0/0 detail sub-row).
        $data = app(BalanceSheetService::class)->getBalanceSheetData(
            Request::create('/api/balance-sheet', 'GET', ['as_of_date' => now()->toDateString()])
        );
        $printRow = collect($data['assets'])->firstWhere('kode', '1-1350');
        $this->assertNull($printRow, 'net-zero pair must not clutter the print output');
    }

    /** Backfill opening balance must value inventory from product_stores (multistore), not products.stok (stays 0). */
    public function test_backfill_opening_balance_uses_product_stores_inventory(): void
    {
        $this->actingAs($this->admin);

        // products.stok is a legacy column left at 0 once multistore is on; real stock is per store.
        $this->product->update(['stok' => 0]);
        $recA = $this->product->storeRecord($this->storeA->uid);
        $recA->stok = 7; // 7 x harga_beli_avg 10.000 = 70.000
        $recA->save();

        Artisan::call('ledger:backfill');

        $this->bindStore($this->storeA);
        $data = app(BalanceSheetService::class)->getBalanceSheetData(
            Request::create('/api/balance-sheet', 'GET', ['as_of_date' => now()->toDateString()])
        );
        $persediaan = collect($data['assets'])->firstWhere('kode', '1-1300');
        $this->assertNotNull($persediaan, 'Persediaan must appear in assets');
        $this->assertEquals(70000, $persediaan['curr']);
    }

    /**
     * Regression: backfill must fetch EVERY store even when StoreContext is bound.
     * The BelongsToStore global scope keys on the bound context, so without removing it
     * the transfer_in movements of other stores are never fetched and their 1-1350
     * GL rows go missing (prod: only Pusat had in-transit rows).
     */
    public function test_backfill_posts_transfer_gl_for_all_stores_when_context_bound(): void
    {
        $this->actingAs($this->admin);

        // Full transfer A -> B: transfer_out @A, transfer_in @B.
        $this->bindStore($this->storeA);
        $this->service()->create([
            'store_uid_destination' => $this->storeB->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 10]],
        ]);
        $transfer = StockTransfer::firstOrFail();
        $item = $transfer->items()->first();
        $this->service()->finalize($transfer);
        $this->bindStore($this->storeB);
        $this->service()->receiveItem($transfer, $item, ['status' => 'received']);

        // Run backfill while a store context is bound — exactly the prod condition
        // where chunk queries after the first leaked the last-bound store scope.
        $this->bindStore($this->storeA);
        Artisan::call('ledger:backfill');

        // Both stores must carry their own 1-1350 GL rows after the backfill.
        $intransitUids = DB::table('transaction_coa_mappings')->where('slot', 'movement_intransit')->pluck('uid');
        foreach ([$this->storeA->uid, $this->storeB->uid] as $storeUid) {
            $rows = GeneralLedger::whereIn('transaction_coa_mapping_uid', $intransitUids)
                ->where('store_uid', $storeUid)
                ->get();
            $this->assertGreaterThan(0, $rows->count(), "Store {$storeUid} must keep its in-transit GL rows");
        }
    }
}
