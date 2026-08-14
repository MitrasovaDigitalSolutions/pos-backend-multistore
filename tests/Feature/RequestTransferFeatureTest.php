<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\RequestTransfer;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SupplierSale;
use App\Models\User;
use App\Services\RequestTransferService;
use App\Support\StoreContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class RequestTransferFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Store $pusat;

    protected Store $storeA;

    protected Store $storeB;

    protected Supplier $supplier;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_request_transfer',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->admin->assignRole('admin');

        $this->pusat = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko Pusat', 'is_active' => true, 'is_central' => true]);
        $this->storeA = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko A', 'is_active' => true]);
        $this->storeB = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Toko B', 'is_active' => true]);

        $this->supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Supplier Satu',
        ]);

        $this->product = Product::create([
            'nama' => 'Produk RT',
            'harga_beli' => 8000,
            'harga_jual' => 12000,
            'harga_beli_avg' => 8000,
            'stok' => 0,
        ]);

        // Stok pusat default cukup.
        $rec = $this->product->storeRecordOrCreate($this->pusat->uid);
        $rec->stok = 100;
        $rec->harga_beli = 8000;
        $rec->save();
    }

    private function bindStore(Store $store): void
    {
        config(['multistore.enabled' => true]);
        app()->instance(StoreContext::class, new StoreContext($store));
    }

    private function service(): RequestTransferService
    {
        return app(RequestTransferService::class);
    }

    private function requestStore(int $qty, ?SupplierSale $katalog = null, ?string $catatan = null, ?Store $requestTo = null): RequestTransfer
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'supplier_sales_uid' => $katalog?->uid,
            'request_to' => $requestTo?->uid,
            'catatan' => $catatan,
            'items' => [[
                'product_uid' => $this->product->uid,
                'kuantitas' => $qty,
            ]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        return RequestTransfer::latest('created_at')->first();
    }

    private function createKatalog(): SupplierSale
    {
        return SupplierSale::create([
            'supplier_uid' => $this->supplier->uid,
            'nama' => 'Katalog Bulan Ini',
            'status' => 'active',
        ]);
    }

    private function setStock(Store $store, float $stok): void
    {
        $rec = $this->product->storeRecordOrCreate($store->uid);
        $rec->stok = $stok;
        $rec->save();
    }

    /** Sama dengan encoding service: base64url dari request_to|supplier|katalog. */
    private function summaryUid(string $requestTo, ?string $supplierUid, ?string $supplierSalesUid): string
    {
        $key = $requestTo.'|'.($supplierUid ?? '').'|'.($supplierSalesUid ?? '');

        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }

    /** Setiap submit = 1 request sendiri dengan nomor REQ-xxx. */
    public function test_store_creates_one_request_per_submit(): void
    {
        $transfer = $this->requestStore(5);

        $this->assertStringStartsWith('REQ-', $transfer->nomor_request);
        $this->assertEquals('pending', $transfer->status);
        $this->assertEquals($this->supplier->uid, $transfer->supplier_uid);
        $this->assertNull($transfer->supplier_sales_uid);
        $this->assertEquals($this->storeA->uid, $transfer->request_by);
        $this->assertEquals($this->pusat->uid, $transfer->request_to);
        $this->assertEquals(1, $transfer->items()->count());
        $this->assertEquals(5, (float) $transfer->items()->first()->kuantitas);
        $this->assertEquals($this->storeA->uid, $transfer->items()->first()->store_uid);
    }

    /** Qty 0 diabaikan; wajib minimal 1 item dengan qty > 0. */
    public function test_store_ignores_zero_qty_items(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'items' => [
                ['product_uid' => $this->product->uid, 'kuantitas' => 0],
            ],
        ]);
        $req->setUserResolver(fn () => $this->admin);

        $this->expectException(ValidationException::class);
        $this->service()->store($req);
    }

    /** request_to wajib beda dari peminta (request_by). */
    public function test_store_rejects_request_to_equal_request_by(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'request_to' => $this->storeA->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);

        $this->expectException(ValidationException::class);
        $this->service()->store($req);
    }

    /** Summary incoming dikelompokkan per (request_to, supplier, katalog). */
    public function test_incoming_summarizes_per_supplier_and_catalog(): void
    {
        $katalog = $this->createKatalog();
        $this->requestStore(5, $katalog);
        $this->requestStore(3, $katalog);
        $this->requestStore(2);

        $supplier2 = Supplier::create(['uid' => (string) Str::uuid(), 'nama' => 'Supplier Dua']);
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);
        $req = new Request([
            'supplier_uid' => $supplier2->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 1]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        // Pusat melihat semua summary yang request_to-nya pusat.
        $this->bindStore($this->pusat);
        $res = $this->service()->incoming(new Request);

        $data = $res->getData()->data;
        $this->assertCount(3, $data);

        $withKatalog = collect($data)->firstWhere('supplier_sales_uid', $katalog->uid);
        $this->assertEquals(2, $withKatalog->request_count);
        $this->assertEquals('Katalog Bulan Ini', $withKatalog->supplier_sales_nama);
        $this->assertEquals($this->pusat->uid, $withKatalog->request_to);

        $nullKatalog = collect($data)->firstWhere('supplier_sales_uid', null);
        $this->assertEquals($this->supplier->uid, $nullKatalog->supplier_uid);
        $this->assertEquals(1, $nullKatalog->request_count);

        $supplier2Summary = collect($data)->firstWhere('supplier_uid', $supplier2->uid);
        $this->assertNotNull($supplier2Summary);
    }

    /** Outgoing = summary di mana saya peminta (request_by). */
    public function test_outgoing_shows_own_requests(): void
    {
        $this->requestStore(5); // storeA → pusat

        $this->bindStore($this->storeA);
        $res = $this->service()->outgoing(new Request);
        $data = $res->getData()->data;

        $this->assertCount(1, $data);
        $this->assertEquals($this->pusat->uid, $data[0]->request_to);

        // Incoming storeA kosong (tidak ada yang meminta ke storeA).
        $resIn = $this->service()->incoming(new Request);
        $this->assertCount(0, $resIn->getData()->data);
    }

    /** Request antar cabang: hanya toko terkait yang melihat summary-nya. */
    public function test_branch_to_branch_visibility(): void
    {
        $this->requestStore(5, null, null, $this->storeB); // A → B

        // B melihat incoming-nya.
        $this->bindStore($this->storeB);
        $resB = $this->service()->incoming(new Request);
        $dataB = $resB->getData()->data;
        $this->assertCount(1, $dataB);
        $this->assertEquals($this->storeB->uid, $dataB[0]->request_to);

        // Pusat TIDAK melihat request A→B (request_to-nya bukan pusat).
        $this->bindStore($this->pusat);
        $resP = $this->service()->incoming(new Request);
        $this->assertCount(0, $resP->getData()->data);

        // A melihat outgoing-nya.
        $this->bindStore($this->storeA);
        $resA = $this->service()->outgoing(new Request);
        $this->assertCount(1, $resA->getData()->data);

        // Store B tidak melihat summary request A→pusat.
        $this->requestStore(2, null, null, $this->pusat); // A → pusat
        $this->bindStore($this->storeB);
        $resB2 = $this->service()->incoming(new Request);
        $this->assertCount(1, $resB2->getData()->data);
        $this->assertEquals($this->storeB->uid, $resB2->getData()->data[0]->request_to);
    }

    /** 1 supplier bisa punya >1 summary aktif (beda katalog) sekaligus. */
    public function test_two_summaries_same_supplier_coexist(): void
    {
        $katalog1 = $this->createKatalog();
        $katalog2 = SupplierSale::create([
            'supplier_uid' => $this->supplier->uid,
            'nama' => 'Katalog Kedua',
            'status' => 'active',
        ]);

        $this->requestStore(5, $katalog1);
        $this->requestStore(2, $katalog2);

        $this->bindStore($this->pusat);
        $res = $this->service()->incoming(new Request);
        $data = $res->getData()->data;

        $this->assertCount(2, $data);
        $this->assertEquals(
            [$katalog1->uid, $katalog2->uid],
            collect($data)->pluck('supplier_sales_uid')->sort()->values()->all()
        );
    }

    /** Non-involved store tidak bisa lihat detail summary. */
    public function test_show_denied_for_non_involved_store(): void
    {
        $this->requestStore(5, null, null, $this->storeB); // A → B

        $this->bindStore($this->pusat); // pusat tidak terlibat
        $this->expectException(NotFoundHttpException::class);
        $this->service()->show($this->summaryUid($this->storeB->uid, $this->supplier->uid, null), new Request);
    }

    /** Detail menampilkan stok toko sumber (bukan selalu pusat). */
    public function test_show_checks_source_store_stock(): void
    {
        $this->requestStore(5, null, null, $this->storeB); // A → B
        $this->setStock($this->storeB, 3);

        $this->bindStore($this->storeB);
        $res = $this->service()->show($this->summaryUid($this->storeB->uid, $this->supplier->uid, null), new Request);

        $items = $res->getData()->data->items;
        $this->assertEquals(3, (float) $items[0]->stok_source);
        $this->assertFalse($items[0]->cukup);
        $this->assertEquals($this->product->barcode, $items[0]->barcode);
        $this->assertEquals(8000, (int) $items[0]->harga_beli);
        $this->assertEquals(12000, (int) $items[0]->harga_jual);
    }

    /** Reject: semua request pending dalam summary → rejected. */
    public function test_reject_all_pending_in_summary(): void
    {
        $this->requestStore(5);
        $this->requestStore(3);

        $this->bindStore($this->pusat);
        $res = $this->service()->reject($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals(2, RequestTransfer::where('status', 'rejected')->count());
        $this->assertEquals(0, RequestTransfer::where('status', 'pending')->count());
    }

    /** Non-source store tidak bisa memproses summary. */
    public function test_process_denied_for_non_source_store(): void
    {
        $this->requestStore(5, null, null, $this->storeB); // A → B

        $this->bindStore($this->pusat);
        $this->expectException(HttpException::class);
        $this->service()->reject($this->summaryUid($this->storeB->uid, $this->supplier->uid, null), new Request);
    }

    /** Order: 1 PO qty selisih (permintaan - stok sumber), store sumber. */
    public function test_order_creates_single_po_only_shortfall(): void
    {
        // StoreA 3 pcs + StoreB 5 pcs untuk supplier sama, tanpa katalog.
        $this->requestStore(3);
        $this->actingAs($this->admin);
        $this->bindStore($this->storeB);
        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        // Stok pusat hanya 3 dari 8 diminta → PO 5.
        $this->setStock($this->pusat, 3);

        $this->bindStore($this->pusat);
        $res = $this->service()->order($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);

        $this->assertEquals(201, $res->getStatusCode());
        $po = $res->getData()->data;
        $this->assertEquals('ordered', $po->status);
        $this->assertEquals($this->pusat->uid, $po->store_uid);
        $this->assertEquals(1, count($po->items));
        $this->assertEquals(5, (float) $po->items[0]->kuantitas);
        $this->assertEquals(8000, (int) $po->items[0]->harga_estimasi);
        $this->assertEquals(40000, (int) $po->nilai_estimasi);

        $this->assertEquals(2, RequestTransfer::where('status', 'ordered')->count());
        $this->assertEquals(3, (float) RequestTransfer::first()->items()->first()->qty_dipesan);
    }

    /** Order antar cabang: PO store_uid = request_to (toko sumber cabang). */
    public function test_order_at_branch_po_store_is_request_to(): void
    {
        $this->requestStore(5, null, null, $this->storeB); // A → B
        $this->setStock($this->storeB, 2); // B kurang → PO 3

        $this->bindStore($this->storeB);
        $res = $this->service()->order($this->summaryUid($this->storeB->uid, $this->supplier->uid, null), new Request);

        $po = $res->getData()->data;
        $this->assertEquals($this->storeB->uid, $po->store_uid);
        $this->assertEquals(3, (float) $po->items[0]->kuantitas);
    }

    /** Order gagal jika semua item sudah tersedia di stok sumber. */
    public function test_order_fails_when_stock_sufficient(): void
    {
        $this->requestStore(5); // A → pusat, stok pusat 100

        $this->bindStore($this->pusat);
        $this->expectException(ValidationException::class);
        $this->service()->order($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);
    }

    /** Request tanpa supplier: order wajib kirim supplier_uid di body. */
    public function test_order_requires_supplier_when_request_has_none(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => null,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        $this->setStock($this->pusat, 0);
        $this->bindStore($this->pusat);

        // Tanpa supplier di body → error.
        $this->expectException(ValidationException::class);
        $this->service()->order($this->summaryUid($this->pusat->uid, null, null), new Request);
    }

    /** Request tanpa supplier: order dengan supplier di body → PO pakai supplier itu. */
    public function test_order_with_supplier_in_body_for_supplierless_request(): void
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => null,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        $this->setStock($this->pusat, 0);
        $this->bindStore($this->pusat);

        $orderReq = new Request(['supplier_uid' => $this->supplier->uid]);
        $res = $this->service()->order($this->summaryUid($this->pusat->uid, null, null), $orderReq);

        $po = $res->getData()->data;
        $this->assertEquals($this->supplier->uid, $po->supplier_uid);
        $this->assertEquals('Supplier Satu', $po->supplier_name);
        $this->assertEquals(5, (float) $po->items[0]->kuantitas);
    }

    /** Send: per cabang asal 1 StockTransfer draft (source = request_to), semua → transferred. */
    public function test_send_creates_draft_transfer_per_branch(): void
    {
        $this->requestStore(3); // storeA → pusat
        $this->actingAs($this->admin);
        $this->bindStore($this->storeB);
        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        $this->bindStore($this->pusat);
        $res = $this->service()->send($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);

        $this->assertEquals(201, $res->getStatusCode());
        $created = $res->getData()->data;
        $this->assertCount(2, $created);

        $drafts = StockTransfer::where('status', 'draft')->get();
        $this->assertCount(2, $drafts);
        $this->assertEquals($this->pusat->uid, $drafts->pluck('store_uid_source')->unique()->first());
        $this->assertEqualsCanonicalizing(
            [$this->storeA->uid, $this->storeB->uid],
            $drafts->pluck('store_uid_destination')->all()
        );

        $this->assertEquals(2, RequestTransfer::where('status', 'transferred')->count());
        $this->assertEquals(3, (float) RequestTransfer::first()->items()->first()->qty_dikirim);
    }

    /** Send antar cabang: source = request_to (cabang B), dest = peminta (A). */
    public function test_send_from_branch_source_is_request_to(): void
    {
        $this->requestStore(3, null, null, $this->storeB); // A → B
        $this->setStock($this->storeB, 10);

        $this->bindStore($this->storeB);
        $res = $this->service()->send($this->summaryUid($this->storeB->uid, $this->supplier->uid, null), new Request);

        $this->assertEquals(201, $res->getStatusCode());
        $created = $res->getData()->data;
        $this->assertCount(1, $created);

        $draft = StockTransfer::where('status', 'draft')->first();
        $this->assertEquals($this->storeB->uid, $draft->store_uid_source);
        $this->assertEquals($this->storeA->uid, $draft->store_uid_destination);
        $this->assertEquals(1, RequestTransfer::where('status', 'transferred')->count());
    }

    /** Send gagal jika stok toko sumber tidak cukup. */
    public function test_send_fails_when_source_stock_insufficient(): void
    {
        $this->requestStore(3);
        $this->setStock($this->pusat, 2);

        $this->bindStore($this->pusat);

        $this->expectException(ValidationException::class);
        $this->service()->send($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);
    }

    /** Request baru setelah summary diproses = summary baru. */
    public function test_new_request_after_processing_is_new_summary(): void
    {
        $this->requestStore(3);
        $this->setStock($this->pusat, 0);
        $this->bindStore($this->pusat);
        $this->service()->order($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);

        // Request baru untuk supplier+katalog yang sama.
        $this->requestStore(4);

        $this->bindStore($this->pusat);
        $res = $this->service()->incoming(new Request);
        $data = $res->getData()->data;

        $this->assertCount(1, $data);
        $this->assertEquals(1, $data[0]->request_count);
    }

    /** Order menghasilkan 1 PO yang tercatat di tabel purchase_orders. */
    public function test_order_persists_po_and_items(): void
    {
        $this->requestStore(10);
        $this->setStock($this->pusat, 0);

        $this->bindStore($this->pusat);
        $this->service()->order($this->summaryUid($this->pusat->uid, $this->supplier->uid, null), new Request);

        $po = PurchaseOrder::first();
        $this->assertNotNull($po);
        $this->assertEquals('ordered', $po->status);
        $this->assertEquals($this->supplier->uid, $po->supplier_uid);
        $this->assertEquals(10, (float) $po->items()->first()->kuantitas);
    }
}
