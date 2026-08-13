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

    private function requestStore(int $qty, ?SupplierSale $katalog = null, ?string $catatan = null): RequestTransfer
    {
        $this->actingAs($this->admin);
        $this->bindStore($this->storeA);

        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'supplier_sales_uid' => $katalog?->uid,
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

    /** Setiap submit = 1 request sendiri dengan nomor REQ-xxx. */
    public function test_store_creates_one_request_per_submit(): void
    {
        $transfer = $this->requestStore(5);

        $this->assertStringStartsWith('REQ-', $transfer->nomor_request);
        $this->assertEquals('pending', $transfer->status);
        $this->assertEquals($this->supplier->uid, $transfer->supplier_uid);
        $this->assertNull($transfer->supplier_sales_uid);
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

    /** Summary dikelompokkan per (supplier, katalog), termasuk bucket tanpa katalog. */
    public function test_index_summarizes_per_supplier_and_catalog(): void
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

        // Admin pusat melihat semua summary.
        $this->bindStore($this->pusat);
        $res = $this->service()->index(new Request);

        $data = $res->getData()->data;
        $this->assertCount(3, $data);

        $withKatalog = collect($data)->firstWhere('supplier_sales_uid', $katalog->uid);
        $this->assertEquals(2, $withKatalog->request_count);
        $this->assertEquals('Katalog Bulan Ini', $withKatalog->supplier_sales_nama);

        $nullKatalog = collect($data)->firstWhere('supplier_sales_uid', null);
        $this->assertEquals($this->supplier->uid, $nullKatalog->supplier_uid);
        $this->assertEquals(1, $nullKatalog->request_count);

        $supplier2Summary = collect($data)->firstWhere('supplier_uid', $supplier2->uid);
        $this->assertNotNull($supplier2Summary);
    }

    /** Cabang hanya melihat summary yang berisi item milik store-nya. */
    public function test_branch_only_sees_own_summary(): void
    {
        $this->requestStore(5); // storeA

        // StoreB membuat request sendiri.
        $this->actingAs($this->admin);
        $this->bindStore($this->storeB);
        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 2]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        // StoreA hanya melihat summary miliknya (1 request).
        $this->bindStore($this->storeA);
        $res = $this->service()->index(new Request);
        $data = $res->getData()->data;
        $this->assertCount(1, $data);
        $this->assertEquals(1, $data[0]->request_count);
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
        $res = $this->service()->index(new Request);
        $data = $res->getData()->data;

        $this->assertCount(2, $data);
        $this->assertEquals(
            [$katalog1->uid, $katalog2->uid],
            collect($data)->pluck('supplier_sales_uid')->sort()->values()->all()
        );
    }

    /** Reject: semua request pending dalam summary → rejected. */
    public function test_reject_all_pending_in_summary(): void
    {
        $this->requestStore(5);
        $this->requestStore(3);

        $this->bindStore($this->pusat);
        $res = $this->service()->reject($this->supplier->uid, null, new Request);

        $this->assertEquals(200, $res->getStatusCode());
        $this->assertEquals(2, RequestTransfer::where('status', 'rejected')->count());
        $this->assertEquals(0, RequestTransfer::where('status', 'pending')->count());
    }

    /** Order: 1 PO qty gabungan (store pusat), semua → ordered, item → qty_dipesan. */
    public function test_order_creates_single_po(): void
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

        $this->bindStore($this->pusat);
        $res = $this->service()->order($this->supplier->uid, null, new Request);

        $this->assertEquals(201, $res->getStatusCode());
        $po = $res->getData()->data;
        $this->assertEquals('ordered', $po->status);
        $this->assertEquals($this->pusat->uid, $po->store_uid);
        $this->assertEquals(1, count($po->items));
        $this->assertEquals(8, (float) $po->items[0]->kuantitas);
        $this->assertEquals(8000, (int) $po->items[0]->harga_estimasi);
        $this->assertEquals(64000, (int) $po->nilai_estimasi);

        $this->assertEquals(2, RequestTransfer::where('status', 'ordered')->count());
        $this->assertEquals(3, (float) RequestTransfer::first()->items()->first()->qty_dipesan);
    }

    /** Send: per cabang asal 1 StockTransfer draft (source = pusat), semua → transferred. */
    public function test_send_creates_draft_transfer_per_branch(): void
    {
        $this->requestStore(3); // storeA
        $this->actingAs($this->admin);
        $this->bindStore($this->storeB);
        $req = new Request([
            'supplier_uid' => $this->supplier->uid,
            'items' => [['product_uid' => $this->product->uid, 'kuantitas' => 5]],
        ]);
        $req->setUserResolver(fn () => $this->admin);
        $this->service()->store($req);

        $this->bindStore($this->pusat);
        $res = $this->service()->send($this->supplier->uid, null, new Request);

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

    /** Send gagal jika stok pusat tidak cukup. */
    public function test_send_fails_when_central_stock_insufficient(): void
    {
        $this->requestStore(3);

        $rec = $this->product->storeRecord($this->pusat->uid);
        $rec->stok = 2;
        $rec->save();

        $this->bindStore($this->pusat);

        $this->expectException(ValidationException::class);
        $this->service()->send($this->supplier->uid, null, new Request);
    }

    /** Request baru setelah summary diproses = summary baru. */
    public function test_new_request_after_processing_is_new_summary(): void
    {
        $this->requestStore(3);
        $this->bindStore($this->pusat);
        $this->service()->order($this->supplier->uid, null, new Request);

        // Request baru untuk supplier+katalog yang sama.
        $this->requestStore(4);

        $this->bindStore($this->pusat);
        $res = $this->service()->index(new Request);
        $data = $res->getData()->data;

        $this->assertCount(1, $data);
        $this->assertEquals(1, $data[0]->request_count);
    }

    /** Order menghasilkan 1 PO yang tercatat di tabel purchase_orders. */
    public function test_order_persists_po_and_items(): void
    {
        $this->requestStore(10);

        $this->bindStore($this->pusat);
        $this->service()->order($this->supplier->uid, null, new Request);

        $po = PurchaseOrder::first();
        $this->assertNotNull($po);
        $this->assertEquals('ordered', $po->status);
        $this->assertEquals($this->supplier->uid, $po->supplier_uid);
        $this->assertEquals(10, (float) $po->items()->first()->kuantitas);
    }
}
