<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GeneralLedger;
use App\Models\Product;
use App\Models\Production;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LedgerPostingService;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductionActualCostingTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $admin;
    private CashAccount $cashAccount;
    private ChartOfAccount $expenseCoa;
    private ExpenseCategory $expenseCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        $this->seed(UnitSeeder::class);
        app(LedgerPostingService::class)->clearCaches();

        $this->store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Gudang Pusat Konveksi',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Produksi',
            'username' => 'admin_produksi',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');
        $this->admin->stores()->attach($this->store->uid);

        $this->cashAccount = CashAccount::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Kas Utama Konveksi',
            'tipe' => 'cash',
            'saldo' => 5000000,
        ]);

        $this->expenseCoa = ChartOfAccount::create([
            'kode' => '5-6600',
            'nama' => 'Beban Biaya Langsung Produksi',
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
        ]);

        $this->expenseCategory = ExpenseCategory::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Upah & Proses Batch Produksi',
            'is_recurring' => false,
            'chart_of_account_uid' => $this->expenseCoa->uid,
        ]);
    }

    private function createProduct(string $nama, bool $isRaw, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'store_uid' => $this->store->uid,
            'nama' => $nama,
            'barcode' => 'PRD-' . Str::random(8),
            'tipe_produk' => 'standar',
            'stok' => 0,
            'harga_beli' => 0,
            'harga_beli_avg' => 0,
            'harga_jual' => 50000,
            'margin' => 0,
            'is_grosir' => false,
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => $isRaw,
            'satuan' => $isRaw ? 'Kg' : 'Pcs',
        ], $overrides));
    }

    public function test_maroon_tua_golden_fixture_100_good_4_reject_without_bom(): void
    {
        // Bahan baku MAROON TUA (tanpa BOM sama sekali):
        // Kain 25.4 kg @ 116.500 = 2.959.100, Rib 143.920, Benang 140.000 -> Bahan = 3.243.020
        // Biaya proses (tarif seragam 6.3, fleksibel per batch 6.8): 572.000
        // Total biaya bersih batch = 3.815.020
        $kain = $this->createProduct('Kain Combed 24s Maroon Tua', true, [
            'stok' => 25.4,
            'harga_beli' => 116500,
            'harga_beli_avg' => 116500,
            'harga_jual' => 0,
        ]);
        $rib = $this->createProduct('Rib Combed Maroon Tua', true, [
            'stok' => 1,
            'harga_beli' => 143920,
            'harga_beli_avg' => 143920,
            'harga_jual' => 0,
            'satuan' => 'Paket',
        ]);
        $benang = $this->createProduct('Benang Jahit + Obras Maroon', true, [
            'stok' => 1,
            'harga_beli' => 140000,
            'harga_beli_avg' => 140000,
            'harga_jual' => 0,
            'satuan' => 'Paket',
        ]);

        // Output 4 SKU (1 produk = 1 size), total 100 bagus + 4 reject = 104 kotor
        $kaosS = $this->createProduct('Kaos Maroon 24s - S', false, ['harga_jual' => 50000]);
        $kaosM = $this->createProduct('Kaos Maroon 24s - M', false, ['harga_jual' => 50000]);
        $kaosL = $this->createProduct('Kaos Maroon 24s - L', false, ['harga_jual' => 50000]);
        $kaosXL = $this->createProduct('Kaos Maroon 24s - XL', false, ['harga_jual' => 50000]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-12-16',
                'metode_alokasi' => 'sales_value',
                'cash_account_uid' => $this->cashAccount->uid,
                'status' => 'completed',
                'catatan' => 'Batch MAROON TUA Fixture',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 25.4],
                    ['product_uid' => $rib->uid, 'kuantitas' => 1],
                    ['product_uid' => $benang->uid, 'kuantitas' => 1],
                ],
                'additional_costs' => [
                    [
                        'expense_category_uid' => $this->expenseCategory->uid,
                        'nama_biaya' => 'Jahit, Sablon, Packing (104 x 5.500)',
                        'nominal' => 572000,
                    ],
                ],
                'outputs' => [
                    ['product_uid' => $kaosS->uid, 'kuantitas' => 25, 'reject_kuantitas' => 1],
                    ['product_uid' => $kaosM->uid, 'kuantitas' => 25, 'reject_kuantitas' => 1],
                    ['product_uid' => $kaosL->uid, 'kuantitas' => 25, 'reject_kuantitas' => 1],
                    ['product_uid' => $kaosXL->uid, 'kuantitas' => 25, 'reject_kuantitas' => 1],
                ],
            ]);

        $res->assertStatus(201);

        $production = Production::with(['outputs', 'additionalCosts.expense'])->findOrFail($res->json('data.uid'));
        $this->assertSame('sales_value', $production->metode_alokasi);
        $this->assertSame($this->cashAccount->uid, $production->cash_account_uid);
        $this->assertEquals(3243020, $production->total_biaya_bahan);
        $this->assertEquals(572000, $production->total_biaya_tambahan);
        $this->assertEquals(3243020, $production->total_biaya_bersih);
        $this->assertEquals(100, (float) $production->total_qty_output);
        $this->assertEquals(4, (float) $production->total_qty_reject);
        $this->assertEquals(124732, (int) $production->total_nilai_reject);

        // HPP murni bahan baku = round(3.243.020 / 104) = 31.183 (biaya 572.000 masuk Expense kas, bukan HPP)
        foreach ($production->outputs as $out) {
            $this->assertSame(31183, (int) $out->hpp_satuan);
            $this->assertSame(779575, (int) $out->subtotal_hpp);
            $this->assertSame(31183, (int) $out->nilai_reject);
        }

        // Stok barang jadi bertambah HANYA qty bagus (25 masing-masing -> total 100), bukan 104
        foreach ([$kaosS, $kaosM, $kaosL, $kaosXL] as $kaos) {
            $kaos->refresh();
            $rec = $kaos->stockPriceRecord($this->store->uid);
            $this->assertEquals(25, (float) $rec->stok);
            $this->assertEquals(31183, (int) $rec->harga_beli);
            $this->assertEquals(31183, (int) $rec->harga_beli_avg);
        }

        // Jurnal GL produksi seimbang + rugi reject masuk COA 5-6500 (tanpa Cr 2-1100!)
        $coaInv = ChartOfAccount::where('kode', '1-1400')->firstOrFail();
        $coaReject = ChartOfAccount::where('kode', '5-6500')->firstOrFail();
        $coaGain = ChartOfAccount::where('kode', '4-2400')->firstOrFail();
        $coaAp = ChartOfAccount::where('kode', '2-1100')->firstOrFail();

        $glRows = GeneralLedger::where('reference_type', 'production')
            ->where('reference_uid', $production->uid)
            ->get();

        $this->assertEquals($glRows->sum('debit'), $glRows->sum('credit'));
        $this->assertEquals(3118300, (int) $glRows->where('chart_of_account_uid', $coaInv->uid)->sum('debit'));
        $this->assertEquals(124732, (int) $glRows->where('chart_of_account_uid', $coaReject->uid)->sum('debit'));
        $this->assertEquals(3243020, (int) $glRows->where('chart_of_account_uid', $coaInv->uid)->sum('credit'));
        $this->assertEquals(0, (int) $glRows->where('chart_of_account_uid', $coaAp->uid)->sum('credit'));
        // Diff pembulatan: 3.118.300 + 124.732 - 3.243.020 = 12
        $this->assertEquals(12, (int) $glRows->where('chart_of_account_uid', $coaGain->uid)->sum('credit'));

        // Biaya tambahan tercatat sebagai Expense resmi menggunakan COA pembanding dari ExpenseCategory & memotong Kas
        $this->cashAccount->refresh();
        $this->assertSame(5000000 - 572000, (int) $this->cashAccount->saldo);

        $linkedExpense = $production->additionalCosts->first()->expense;
        $this->assertNotNull($linkedExpense);
        $this->assertSame(572000, (int) $linkedExpense->amount);
        $expenseGl = GeneralLedger::where('reference_type', 'expense')->where('reference_uid', $linkedExpense->uid)->get();
        $this->assertEquals(572000, (int) $expenseGl->where('chart_of_account_uid', $this->expenseCoa->uid)->sum('debit'));
    }

    public function test_sales_value_allocation_with_unequal_quantities_and_different_prices(): void
    {
        $kain = $this->createProduct('Kain Fleece Hitam', true, [
            'stok' => 50,
            'harga_beli' => 110000,
            'harga_beli_avg' => 110000,
            'harga_jual' => 0,
        ]);

        // 1 produk = 1 size, harga jual berbeda
        $kaosM = $this->createProduct('Kaos Hitam - Size M', false, ['harga_jual' => 50000]);
        $kaos2XL = $this->createProduct('Kaos Hitam - Size 2XL', false, ['harga_jual' => 55000]);
        $kaos3XL = $this->createProduct('Kaos Hitam - Size 3XL', false, ['harga_jual' => 60000]);

        // Bahan = 20 kg * 110.000 = 2.200.000; Biaya Langsung Batch = 400.000 (masuk Expense, tidak masuk HPP); Total Kotor = 80 pcs
        $res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-12-16',
                'metode_alokasi' => 'sales_value',
                'cash_account_uid' => $this->cashAccount->uid,
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 20],
                ],
                'additional_costs' => [
                    ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Jahit + Sablon + Packing', 'nominal' => 400000],
                ],
                'outputs' => [
                    ['product_uid' => $kaosM->uid, 'kuantitas' => 40, 'reject_kuantitas' => 0],
                    ['product_uid' => $kaos2XL->uid, 'kuantitas' => 20, 'reject_kuantitas' => 0],
                    ['product_uid' => $kaos3XL->uid, 'kuantitas' => 15, 'reject_kuantitas' => 5],
                ],
            ]);

        $res->assertStatus(201);

        $production = Production::with('outputs')->findOrFail($res->json('data.uid'));
        $outM = $production->outputs->firstWhere('product_uid', $kaosM->uid);
        $out2XL = $production->outputs->firstWhere('product_uid', $kaos2XL->uid);
        $out3XL = $production->outputs->firstWhere('product_uid', $kaos3XL->uid);

        // Sales weights: M=2.0M, 2XL=1.1M, 3XL=1.2M (sum=4.3M); murni bahan 2.200.000:
        // M:   round((2.0/4.3 * 2.200.000) / 40) = 25.581
        // 2XL: round((1.1/4.3 * 2.200.000) / 20) = 28.140
        // 3XL: round((1.2/4.3 * 2.200.000) / 20) = 30.698
        $this->assertSame(25581, (int) $outM->hpp_satuan);
        $this->assertSame(28140, (int) $out2XL->hpp_satuan);
        $this->assertSame(30698, (int) $out3XL->hpp_satuan);

        // 3XL hanya bertambah stok 15 bagus; 5 reject = 153.490
        $this->assertSame(15 * 30698, (int) $out3XL->subtotal_hpp);
        $this->assertSame(5 * 30698, (int) $out3XL->nilai_reject);

        $kaos3XL->refresh();
        $this->assertEquals(15, (float) $kaos3XL->stockPriceRecord($this->store->uid)->stok);

        $glRows = GeneralLedger::where('reference_type', 'production')
            ->where('reference_uid', $production->uid)
            ->get();
        $this->assertEquals($glRows->sum('debit'), $glRows->sum('credit'));
    }

    public function test_multi_batch_moving_average_chain_batch1_kulakan2_batch2(): void
    {
        $supplier = Supplier::create([
            'uid' => (string) Str::uuid(),
            'store_uid' => $this->store->uid,
            'nama' => 'Supplier Kain Utama',
        ]);

        $kain = $this->createProduct('Kain Combed 24s Navy', true, [
            'stok' => 0,
            'harga_beli' => 0,
            'harga_beli_avg' => 0,
            'harga_jual' => 0,
        ]);
        $paketAksesoris = $this->createProduct('Paket Rib & Benang Navy', true, [
            'stok' => 10,
            'harga_beli' => 226500,
            'harga_beli_avg' => 226500,
            'harga_jual' => 0,
            'satuan' => 'Paket',
        ]);
        $kaosNavyL = $this->createProduct('Kaos Navy 24s - Size L', false, ['harga_jual' => 50000]);

        // 1. Kulakan 1: 25.4 kg @ 116.500 -> avg harus tepat 116.500 (F0)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'nomor_faktur' => 'INV-NAVY-01',
                'metode_transaksi' => 'credit',
                'items' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 25.4, 'harga_beli' => 116500],
                ],
            ])
            ->assertStatus(201);

        // 2. Batch 1: Pakai 22 kg (+1 paket rib/benang) = 2.789.500 bahan (HPP murni bahan) + 528.000 Expense kas
        // Output 92 bagus + 4 reject = 96 kotor -> HPP = round(2.789.500 / 96) = 29.057, sisa kain = 3.4 kg
        $b1Res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-12-16',
                'metode_alokasi' => 'sales_value',
                'cash_account_uid' => $this->cashAccount->uid,
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 22],
                    ['product_uid' => $paketAksesoris->uid, 'kuantitas' => 1],
                ],
                'additional_costs' => [
                    ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Jahit & Sablon Batch 1', 'nominal' => 528000],
                ],
                'outputs' => [
                    ['product_uid' => $kaosNavyL->uid, 'kuantitas' => 92, 'reject_kuantitas' => 4],
                ],
            ]);

        $b1Res->assertStatus(201);
        $b1 = Production::with('outputs')->findOrFail($b1Res->json('data.uid'));
        $this->assertSame(29057, (int) $b1->outputs->first()->hpp_satuan);

        $kain->refresh();
        $kainRec = $kain->stockPriceRecord($this->store->uid);
        $this->assertEqualsWithDelta(3.4, (float) $kainRec->stok, 0.001);

        // 3. Kulakan 2: 21 kg @ 118.000 -> avg menjadi round((3.4*116500 + 21*118000)/24.4) = 117.791
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchase/receiving/bulk', [
                'supplier_uid' => $supplier->uid,
                'nomor_faktur' => 'INV-NAVY-02',
                'metode_transaksi' => 'credit',
                'items' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 21, 'harga_beli' => 118000],
                ],
            ])
            ->assertStatus(201);

        $kainRec->refresh();
        $this->assertEqualsWithDelta(24.4, (float) $kainRec->stok, 0.001);
        $this->assertEquals(117791, (int) $kainRec->harga_beli_avg);

        // 4. Batch 2: Pakai habis 24.4 kg (otomatis harga avg 117.791 -> 2.874.100); Expense kas 839.400 tidak masuk HPP
        // Output 104 bagus -> HPP = round(2.874.100 / 104) = 27.636; sisa kain = 0
        $b2Res = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => '2026-12-16',
                'metode_alokasi' => 'sales_value',
                'cash_account_uid' => $this->cashAccount->uid,
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $kain->uid, 'kuantitas' => 24.4],
                ],
                'additional_costs' => [
                    ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Proses & Sablon Batch 2', 'nominal' => 839400],
                ],
                'outputs' => [
                    ['product_uid' => $kaosNavyL->uid, 'kuantitas' => 104, 'reject_kuantitas' => 0],
                ],
            ]);

        $b2Res->assertStatus(201);
        $b2 = Production::with('outputs')->findOrFail($b2Res->json('data.uid'));
        $this->assertSame(27636, (int) $b2->outputs->first()->hpp_satuan);

        $kainRec->refresh();
        $this->assertEqualsWithDelta(0, (float) $kainRec->stok, 0.001);

        $glB2 = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $b2->uid)->get();
        $this->assertEquals($glB2->sum('debit'), $glB2->sum('credit'));
    }

    public function test_all_reject_output_row_preview_matches_saved_and_void_reverses_cleanly(): void
    {
        $kain = $this->createProduct('Kain Putih 30s', true, [
            'stok' => 10,
            'harga_beli' => 100000,
            'harga_beli_avg' => 100000,
            'harga_jual' => 0,
        ]);
        $kaosNormal = $this->createProduct('Kaos Putih - M', false, ['harga_jual' => 40000]);
        $kaosSemuaReject = $this->createProduct('Kaos Putih - S', false, ['harga_jual' => 40000]);

        $payload = [
            'tanggal_mulai' => '2026-12-16',
            'metode_alokasi' => 'sales_value',
            'cash_account_uid' => $this->cashAccount->uid,
            'status' => 'draft',
            'materials' => [
                ['product_uid' => $kain->uid, 'kuantitas' => 2.6, 'keterangan' => 'Sisa rol rak A'],
            ],
            'additional_costs' => [
                ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Biaya Proses', 'nominal' => 65000],
            ],
            'outputs' => [
                ['product_uid' => $kaosNormal->uid, 'kuantitas' => 10, 'reject_kuantitas' => 1],
                ['product_uid' => $kaosSemuaReject->uid, 'kuantitas' => 0, 'reject_kuantitas' => 2],
            ],
        ];

        // 1. Preview HPP murni bahan = 260.000 / 13 = 20.000/pcs; biaya 65.000 dicatat terpisah
        $previewRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', $payload);

        $previewRes->assertOk()
            ->assertJsonPath('data.total_qty_output', 10)
            ->assertJsonPath('data.total_qty_reject', 3)
            ->assertJsonPath('data.total_biaya_tambahan', 65000)
            ->assertJsonPath('data.total_biaya_bersih', 260000)
            ->assertJsonPath('data.total_alokasi_hpp', 200000)
            ->assertJsonPath('data.total_nilai_reject', 60000)
            ->assertJsonPath('data.materials.0.keterangan', 'Sisa rol rak A')
            ->assertJsonPath('data.outputs.1.subtotal_hpp', 0)
            ->assertJsonPath('data.outputs.1.nilai_reject', 40000);

        // 2. Save draft + update + show (draft belum memotong saldo kas)
        $draftRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', $payload);
        $draftRes->assertStatus(201);
        $uid = $draftRes->json('data.uid');
        $this->assertSame(5000000, (int) $this->cashAccount->fresh()->saldo);

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/productions/{$uid}")
            ->assertOk()
            ->assertJsonPath('data.total_qty_reject', 3)
            ->assertJsonPath('data.cash_account_uid', $this->cashAccount->uid)
            ->assertJsonPath('data.materials.0.keterangan', 'Sisa rol rak A')
            ->assertJsonPath('data.additional_costs.0.expense_category_uid', $this->expenseCategory->uid)
            ->assertJsonCount(1, 'data.additional_costs');

        // 2b. Update draft keterangan ke kosong -> tersimpan sebagai null
        $payloadCleared = $payload;
        $payloadCleared['materials'][0]['keterangan'] = '   ';
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/productions/{$uid}", $payloadCleared)
            ->assertOk()
            ->assertJsonPath('data.materials.0.keterangan', null);

        // 3. Finalize draft -> saldo kas berkurang 65.000 & Expense tercipta
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$uid}/finalize", ['tanggal_selesai' => '2026-12-16'])
            ->assertOk();

        $kaosNormal->refresh();
        $kaosSemuaReject->refresh();
        $kain->refresh();

        $this->assertEqualsWithDelta(7.4, (float) $kain->stockPriceRecord($this->store->uid)->stok, 0.001);
        $this->assertEquals(10, (float) $kaosNormal->stockPriceRecord($this->store->uid)->stok);
        $this->assertEquals(0, (float) $kaosSemuaReject->stockPriceRecord($this->store->uid)->stok);
        $this->assertSame(5000000 - 65000, (int) $this->cashAccount->fresh()->saldo);

        $linkedProd = Production::with('additionalCosts.expense')->findOrFail($uid);
        $linkedExpense = $linkedProd->additionalCosts->first()->expense;
        $this->assertNotNull($linkedExpense);
        $this->assertSame('active', $linkedExpense->status);

        // Tidak boleh edit atau void Expense milik produksi secara langsung lewat menu Pengeluaran
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/expenses/{$linkedExpense->uid}", ['amount' => 10000])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->deleteJson("/api/v1/expenses/{$linkedExpense->uid}")
            ->assertStatus(422);

        // Tidak boleh ada movement production_in untuk SKU yang 100% reject
        $this->assertSame(
            0,
            StockMovement::where('referensi_tipe', 'production')
                ->where('referensi_uid', $uid)
                ->where('product_uid', $kaosSemuaReject->uid)
                ->count()
        );

        // 4. Void harus mengembalikan stok bahan ke 10, stok bagus ke 0, saldo kas kembali ke 5jt, Expense void, dan reversal GL
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$uid}/void")
            ->assertOk();

        $kain->refresh();
        $kaosNormal->refresh();
        $linkedExpense->refresh();
        $this->assertEqualsWithDelta(10.0, (float) $kain->stockPriceRecord($this->store->uid)->stok, 0.001);
        $this->assertEquals(0, (float) $kaosNormal->stockPriceRecord($this->store->uid)->stok);
        $this->assertSame(5000000, (int) $this->cashAccount->fresh()->saldo);
        $this->assertSame('void', $linkedExpense->status);
        $this->assertSame(0, GeneralLedger::where('reference_type', 'production')->where('reference_uid', $uid)->count());

        $reversalLedger = CashLedger::where('expense_uid', $linkedExpense->uid)->where('kategori', 'expense_void')->firstOrFail();
        $reversalGl = GeneralLedger::where('reference_type', 'cash_ledger')->where('reference_uid', $reversalLedger->uid)->get();
        $this->assertGreaterThanOrEqual(2, $reversalGl->count());
        $this->assertEquals(65000, (int) $reversalGl->where('chart_of_account_uid', $this->expenseCoa->uid)->sum('credit'));
    }

    public function test_additional_costs_support_per_unit_and_total_modes_together(): void
    {
        $kain = $this->createProduct('Kain Combed 24s Hitam', true, [
            'stok' => 50,
            'harga_beli' => 116500,
            'harga_beli_avg' => 116500,
            'harga_jual' => 0,
        ]);
        $kaosM = $this->createProduct('Kaos Hitam - M', false, ['harga_jual' => 50000]);
        $kaosL = $this->createProduct('Kaos Hitam - L', false, ['harga_jual' => 50000]);

        // Validasi 422 bila per_unit tanpa tarif, atau total tanpa nominal
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', [
                'metode_alokasi' => 'sales_value',
                'materials' => [['product_uid' => $kain->uid, 'kuantitas' => 10]],
                'additional_costs' => [['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Jahit Tanpa Tarif', 'tipe_hitung' => 'per_unit']],
                'outputs' => [['product_uid' => $kaosM->uid, 'kuantitas' => 10, 'reject_kuantitas' => 0]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['additional_costs.0.tarif']);

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', [
                'metode_alokasi' => 'sales_value',
                'materials' => [['product_uid' => $kain->uid, 'kuantitas' => 10]],
                'additional_costs' => [['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Listrik Tanpa Nominal', 'tipe_hitung' => 'total']],
                'outputs' => [['product_uid' => $kaosM->uid, 'kuantitas' => 10, 'reject_kuantitas' => 0]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['additional_costs.0.nominal']);

        // Campuran mode per_unit & total (plus nama_biaya opsional fallback ke nama kategori) untuk 96 pcs kotor:
        $payload96 = [
            'tanggal_mulai' => '2026-12-16',
            'metode_alokasi' => 'sales_value',
            'cash_account_uid' => $this->cashAccount->uid,
            'status' => 'draft',
            'materials' => [
                ['product_uid' => $kain->uid, 'kuantitas' => 24], // 2.796.000
            ],
            'additional_costs' => [
                ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Ongkos Jahit', 'tipe_hitung' => 'per_unit', 'tarif' => 3000],
                ['expense_category_uid' => $this->expenseCategory->uid, 'tipe_hitung' => 'per_unit', 'tarif' => 1500],
                ['expense_category_uid' => $this->expenseCategory->uid, 'nama_biaya' => 'Listrik & Lembur', 'tipe_hitung' => 'total', 'nominal' => 96000],
            ],
            'outputs' => [
                ['product_uid' => $kaosM->uid, 'kuantitas' => 48, 'reject_kuantitas' => 2],
                ['product_uid' => $kaosL->uid, 'kuantitas' => 44, 'reject_kuantitas' => 2],
            ],
        ];

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions/calculate-preview', $payload96)
            ->assertOk()
            ->assertJsonPath('data.total_biaya_tambahan', 528000)
            ->assertJsonPath('data.total_biaya_bersih', 2796000)
            ->assertJsonPath('data.additional_costs.0.tipe_hitung', 'per_unit')
            ->assertJsonPath('data.additional_costs.0.tarif', 3000)
            ->assertJsonPath('data.additional_costs.0.nominal', 288000)
            ->assertJsonPath('data.additional_costs.1.nama_biaya', $this->expenseCategory->nama)
            ->assertJsonPath('data.additional_costs.1.nominal', 144000)
            ->assertJsonPath('data.additional_costs.2.tipe_hitung', 'total')
            ->assertJsonPath('data.additional_costs.2.tarif', null)
            ->assertJsonPath('data.additional_costs.2.nominal', 96000);

        $createRes = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', $payload96);
        $createRes->assertStatus(201);
        $uid = $createRes->json('data.uid');

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->getJson("/api/v1/productions/{$uid}")
            ->assertOk()
            ->assertJsonPath('data.total_biaya_tambahan', 528000)
            ->assertJsonPath('data.additional_costs.0.tipe_hitung', 'per_unit')
            ->assertJsonPath('data.additional_costs.0.tarif', 3000)
            ->assertJsonPath('data.additional_costs.0.nominal', 288000)
            ->assertJsonPath('data.additional_costs.2.tipe_hitung', 'total')
            ->assertJsonPath('data.additional_costs.2.tarif', null)
            ->assertJsonPath('data.additional_costs.2.nominal', 96000);

        // Update draft ke 104 pcs kotor (100 bagus + 4 reject) & langsung completed:
        // per_unit otomatis terhitung ulang: (3000*104) + (1500*104) + 96000 = 312.000 + 156.000 + 96.000 = 564.000
        $payload104 = $payload96;
        $payload104['status'] = 'completed';
        $payload104['outputs'] = [
            ['product_uid' => $kaosM->uid, 'kuantitas' => 52, 'reject_kuantitas' => 2],
            ['product_uid' => $kaosL->uid, 'kuantitas' => 48, 'reject_kuantitas' => 2],
        ];

        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->putJson("/api/v1/productions/{$uid}", $payload104)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_biaya_tambahan', 564000)
            ->assertJsonPath('data.additional_costs.0.nominal', 312000)
            ->assertJsonPath('data.additional_costs.1.nominal', 156000)
            ->assertJsonPath('data.additional_costs.2.nominal', 96000);

        $this->assertSame(5000000 - 564000, (int) $this->cashAccount->fresh()->saldo);
        $glEntries = GeneralLedger::where('reference_type', 'production')->where('reference_uid', $uid)->get();
        $this->assertGreaterThanOrEqual(3, $glEntries->count());
        $this->assertSame((int) $glEntries->sum('debit'), (int) $glEntries->sum('credit'));
    }

    public function test_permission_gate_and_cash_account_validation_for_batch_expenses(): void
    {
        Permission::findOrCreate('manage_production', 'web');
        Permission::findOrCreate('manage_expenses', 'web');
        Permission::findOrCreate('manage_cash_accounts', 'web');

        $staffProduksi = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Staff Produksi',
            'username' => 'staff_produksi',
            'password' => Hash::make('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $staffProduksi->givePermissionTo('manage_production');
        $staffProduksi->stores()->attach($this->store->uid);

        $kain = $this->createProduct('Kain Combed 30s', true, ['stok' => 30, 'harga_beli' => 100000, 'harga_beli_avg' => 100000, 'harga_jual' => 0]);
        $kaosM = $this->createProduct('Kaos 30s - M', false, ['harga_jual' => 45000]);

        // 1. Staff tanpa manage_expenses/manage_cash_accounts boleh produksi TANPA additional_costs
        $this->actingAs($staffProduksi, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'status' => 'completed',
                'materials' => [['product_uid' => $kain->uid, 'kuantitas' => 5]],
                'outputs' => [['product_uid' => $kaosM->uid, 'kuantitas' => 20]],
            ])
            ->assertStatus(201);

        // 2. Staff tanpa manage_expenses/manage_cash_accounts ditolak 403 saat mengirim additional_costs
        $this->actingAs($staffProduksi, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'cash_account_uid' => $this->cashAccount->uid,
                'materials' => [['product_uid' => $kain->uid, 'kuantitas' => 5]],
                'additional_costs' => [['expense_category_uid' => $this->expenseCategory->uid, 'nominal' => 50000]],
                'outputs' => [['product_uid' => $kaosM->uid, 'kuantitas' => 20]],
            ])
            ->assertStatus(403);

        // 3. Finalize dengan additional_costs oleh Admin wajib pilih cash_account_uid & tolak kas register/saldo kurang
        $draftUid = $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson('/api/v1/productions', [
                'status' => 'draft',
                'materials' => [['product_uid' => $kain->uid, 'kuantitas' => 5]],
                'additional_costs' => [['expense_category_uid' => $this->expenseCategory->uid, 'nominal' => 100000]],
                'outputs' => [['product_uid' => $kaosM->uid, 'kuantitas' => 20]],
            ])
            ->assertStatus(201)
            ->json('data.uid');

        // 3a. Staff produksi juga ditolak 403 memfinalisasi draft yang mengandung biaya kas
        $this->actingAs($staffProduksi, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$draftUid}/finalize", ['cash_account_uid' => $this->cashAccount->uid])
            ->assertStatus(403);

        // 3b. Admin finalize tanpa cash_account_uid -> 422
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$draftUid}/finalize")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cash_account_uid']);

        // 3c. Admin pakai akun tipe 'register' -> 422
        $kasRegister = CashAccount::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Laci Kasir 1',
            'tipe' => 'register',
            'saldo' => 9000000,
        ]);
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$draftUid}/finalize", ['cash_account_uid' => $kasRegister->uid])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cash_account_uid']);

        // 3d. Admin pakai akun kas saldo kurang -> 422
        $kasTipis = CashAccount::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Kas Kecil',
            'tipe' => 'cash',
            'saldo' => 25000,
        ]);
        $this->actingAs($this->admin, 'sanctum')
            ->withHeader('X-Store-UID', $this->store->uid)
            ->postJson("/api/v1/productions/{$draftUid}/finalize", ['cash_account_uid' => $kasTipis->uid])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cash_account_uid']);
    }
}
