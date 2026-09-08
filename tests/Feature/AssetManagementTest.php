<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetPenyusutan;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\GeneralLedger;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AssetCategorySeeder;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssetManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $admin;
    protected User $manager;
    protected User $supervisor;
    protected User $cashier;
    protected CashAccount $mainCash;
    protected CashAccount $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolePermissionSeeder::class,
            ChartOfAccountSeeder::class,
            TransactionCoaMappingSeeder::class,
            AssetCategorySeeder::class,
        ]);

        $this->store = Store::create([
            'uid' => (string) \Illuminate\Support\Str::uuid(),
            'nama' => 'Toko Pusat',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_asset',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');

        $this->manager = User::create([
            'name' => 'Manager Store',
            'username' => 'manager_asset',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->manager->assignRole('manajer_toko');

        $this->supervisor = User::create([
            'name' => 'Supervisor POS',
            'username' => 'spv_asset',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->supervisor->assignRole('supervisor');

        $this->cashier = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_asset',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->cashier->assignRole('kasir');

        $this->mainCash = CashAccount::firstOrCreate(
            ['tipe' => 'cash'],
            ['nama' => 'Kas Utama', 'saldo' => 50000000, 'store_uid' => $this->store->uid]
        );
        $this->mainCash->update(['saldo' => 50000000, 'store_uid' => $this->store->uid]);

        $this->bankAccount = CashAccount::firstOrCreate(
            ['tipe' => 'bank'],
            ['nama' => 'Rekening Bank', 'saldo' => 100000000, 'store_uid' => $this->store->uid]
        );
        $this->bankAccount->update(['saldo' => 100000000, 'store_uid' => $this->store->uid]);
    }

    private function headers(): array
    {
        return ['X-Store-UID' => $this->store->uid];
    }

    public function test_seeded_asset_categories_exist_with_3_coas(): void
    {
        $this->assertDatabaseCount('asset_categories', 3);

        $gedung = AssetCategory::where('nama', 'Gedung')->first();
        $this->assertNotNull($gedung);
        $this->assertEquals('1-2200', $gedung->coaAsset->kode);
        $this->assertEquals('1-2290', $gedung->coaAkumulasiPenyusutan->kode);
        $this->assertEquals('5-4100', $gedung->coaBebanPenyusutan->kode);

        $kendaraan = AssetCategory::where('nama', 'Kendaraan')->first();
        $this->assertEquals('1-2400', $kendaraan->coaAsset->kode);
        $this->assertEquals('1-2490', $kendaraan->coaAkumulasiPenyusutan->kode);
        $this->assertEquals('5-4300', $kendaraan->coaBebanPenyusutan->kode);
    }

    public function test_manager_can_create_new_asset_category(): void
    {
        Sanctum::actingAs($this->manager);

        $coaAsset = ChartOfAccount::where('kode', '1-2300')->first();
        $coaAkumulasi = ChartOfAccount::where('kode', '1-2390')->first();
        $coaBeban = ChartOfAccount::where('kode', '5-4200')->first();

        $response = $this->postJson('/api/v1/asset-categories', [
            'kode' => 'KAT-AST-99',
            'nama' => 'Mesin Produksi',
            'coa_asset_uid' => $coaAsset->uid,
            'coa_akumulasi_penyusutan_uid' => $coaAkumulasi->uid,
            'coa_beban_penyusutan_uid' => $coaBeban->uid,
            'keterangan' => 'Mesin-mesin pabrik / produksi',
        ], $this->headers());

        $response->assertStatus(201);
        $this->assertDatabaseHas('asset_categories', ['nama' => 'Mesin Produksi']);

        $category = AssetCategory::where('nama', 'Mesin Produksi')->first();
        $this->assertNotNull($category->coaAsset);
        $this->assertNotNull($category->coaAkumulasiPenyusutan);
        $this->assertNotNull($category->coaBebanPenyusutan);

        $this->assertEquals('debit', $category->coaAsset->saldo_normal);
        $this->assertEquals('kredit', $category->coaAkumulasiPenyusutan->saldo_normal);
        $this->assertEquals('expense', $category->coaBebanPenyusutan->tipe);
    }

    public function test_supervisor_can_view_categories_but_cannot_create(): void
    {
        Sanctum::actingAs($this->supervisor);

        $this->getJson('/api/v1/asset-categories', $this->headers())->assertStatus(200);

        $this->postJson('/api/v1/asset-categories', [
            'nama' => 'Illegal Category',
        ], $this->headers())->assertStatus(403);
    }

    public function test_create_asset_with_cash_outflow_reduces_cash_and_posts_gl(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Kendaraan')->first();

        $response = $this->postJson('/api/v1/assets', [
            'nama' => 'Motor Honda Beat Operasional',
            'asset_category_uid' => $category->uid,
            'kode_aset' => 'MTR-001',
            'tanggal_perolehan' => '2026-08-01',
            'harga_perolehan' => 18000000,
            'nilai_residu' => 2000000,
            'sumber_perolehan' => 'kas',
            'cash_account_uid' => $this->bankAccount->uid,
            'catatan' => 'Beli tunai via transfer bank',
        ], $this->headers());

        $response->assertStatus(201);
        $assetUid = $response->json('data.uid');

        $this->assertDatabaseHas('assets', [
            'uid' => $assetUid,
            'nama' => 'Motor Honda Beat Operasional',
            'harga_perolehan' => 18000000,
            'nilai_buku' => 18000000,
            'total_penyusutan' => 0,
            'status' => 'aktif',
        ]);

        // Cash balance reduced
        $this->assertEquals(82000000, $this->bankAccount->fresh()->saldo);

        // General ledger posted: Debit 1-1600 (18M), Credit Bank (18M)
        $glEntries = GeneralLedger::where('reference_type', 'asset_acquisition')
            ->where('reference_uid', $assetUid)
            ->get();

        $this->assertCount(2, $glEntries);
        $debitEntry = $glEntries->firstWhere('debit', 18000000);
        $creditEntry = $glEntries->firstWhere('credit', 18000000);

        $this->assertNotNull($debitEntry);
        $this->assertNotNull($creditEntry);
        $this->assertEquals($category->coa_asset_uid, $debitEntry->chart_of_account_uid);
    }

    public function test_create_asset_with_non_cash_does_not_affect_cash_ledger(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Gedung')->first();
        $modalCoa = ChartOfAccount::where('kode', '3-1000')->first();

        $initialCashSaldo = $this->mainCash->fresh()->saldo;

        $response = $this->postJson('/api/v1/assets', [
            'nama' => 'Ruko Cabang Baru',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-08-01',
            'harga_perolehan' => 500000000,
            'nilai_residu' => 50000000,
            'sumber_perolehan' => 'non_kas',
            'offset_coa_uid' => $modalCoa->uid,
            'catatan' => 'Penyertaan modal aset ruko',
        ], $this->headers());

        $response->assertStatus(201);
        $assetUid = $response->json('data.uid');

        // Cash balance completely untouched
        $this->assertEquals($initialCashSaldo, $this->mainCash->fresh()->saldo);

        // GL: Debit Gedung (500M), Credit Modal (500M)
        $glEntries = GeneralLedger::where('reference_type', 'asset_acquisition')
            ->where('reference_uid', $assetUid)
            ->get();

        $this->assertCount(2, $glEntries);
        $debitEntry = $glEntries->firstWhere('debit', 500000000);
        $creditEntry = $glEntries->firstWhere('credit', 500000000);

        $this->assertEquals($category->coa_asset_uid, $debitEntry->chart_of_account_uid);
        $this->assertEquals($modalCoa->uid, $creditEntry->chart_of_account_uid);
    }

    public function test_manual_asset_penyusutan_updates_book_value_and_posts_gl(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Inventaris')->first();

        $asset = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Komputer Kasir All-in-One',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 12000000,
            'nilai_residu' => 0,
            'total_penyusutan' => 0,
            'nilai_buku' => 12000000,
            'sumber_perolehan' => 'kas',
            'cash_account_uid' => $this->mainCash->uid,
            'status' => 'aktif',
        ]);

        // Susutkan bulan 1: 500.000
        $response = $this->postJson("/api/v1/assets/{$asset->uid}/penyusutan", [
            'tanggal' => '2026-01-31',
            'nominal' => 500000,
            'keterangan' => 'Penyusutan Januari 2026',
        ], $this->headers());

        $response->assertStatus(201);
        $pysUid = $response->json('data.uid');

        $freshAsset = $asset->fresh();
        $this->assertEquals(500000, $freshAsset->total_penyusutan);
        $this->assertEquals(11500000, $freshAsset->nilai_buku);
        $this->assertEquals('aktif', $freshAsset->status);

        // Check GL: Debit Beban Susut (5-1430), Credit Akumulasi Susut (1-1590)
        $glEntries = GeneralLedger::where('reference_type', 'asset_penyusutan')
            ->where('reference_uid', $pysUid)
            ->get();

        $this->assertCount(2, $glEntries);
        $debitEntry = $glEntries->firstWhere('debit', 500000);
        $creditEntry = $glEntries->firstWhere('credit', 500000);

        $this->assertEquals($category->coa_beban_penyusutan_uid, $debitEntry->chart_of_account_uid);
        $this->assertEquals($category->coa_akumulasi_penyusutan_uid, $creditEntry->chart_of_account_uid);
    }

    public function test_penyusutan_cannot_exceed_depreciable_amount(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Inventaris')->first();

        $asset = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Printer Thermal Epson',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 1000000,
            'nilai_residu' => 200000, // max susut = 800.000
            'total_penyusutan' => 0,
            'nilai_buku' => 1000000,
            'sumber_perolehan' => 'non_kas',
            'status' => 'aktif',
        ]);

        // Attempt susut 900.000 -> validation error
        $response = $this->postJson("/api/v1/assets/{$asset->uid}/penyusutan", [
            'tanggal' => '2026-01-31',
            'nominal' => 900000,
        ], $this->headers());

        $response->assertStatus(422);

        // Susut 800.000 -> OK and status becomes 'habis_susut'
        $okResponse = $this->postJson("/api/v1/assets/{$asset->uid}/penyusutan", [
            'tanggal' => '2026-01-31',
            'nominal' => 800000,
        ], $this->headers());

        $okResponse->assertStatus(201);
        $freshAsset = $asset->fresh();
        $this->assertEquals(800000, $freshAsset->total_penyusutan);
        $this->assertEquals(200000, $freshAsset->nilai_buku);
        $this->assertEquals('habis_susut', $freshAsset->status);
    }

    public function test_delete_penyusutan_reverts_book_value_and_gl(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Inventaris')->first();

        $asset = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Scanner Barcode 2D',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 2000000,
            'nilai_residu' => 0,
            'total_penyusutan' => 0,
            'nilai_buku' => 2000000,
            'sumber_perolehan' => 'non_kas',
            'status' => 'aktif',
        ]);

        $pys = AssetPenyusutan::create([
            'store_uid' => $this->store->uid,
            'asset_uid' => $asset->uid,
            'tanggal' => '2026-01-31',
            'nominal' => 500000,
            'nilai_buku_sebelum' => 2000000,
            'nilai_buku_sesudah' => 1500000,
        ]);
        $asset->update(['total_penyusutan' => 500000, 'nilai_buku' => 1500000]);

        $this->assertDatabaseHas('general_ledger', [
            'reference_type' => 'asset_penyusutan',
            'reference_uid' => $pys->uid,
        ]);

        // Delete penyusutan
        $response = $this->deleteJson("/api/v1/assets/penyusutan/{$pys->uid}", [], $this->headers());
        $response->assertStatus(200);

        $this->assertDatabaseMissing('asset_penyusutans', ['uid' => $pys->uid]);
        $this->assertDatabaseMissing('general_ledger', [
            'reference_type' => 'asset_penyusutan',
            'reference_uid' => $pys->uid,
        ]);

        $freshAsset = $asset->fresh();
        $this->assertEquals(0, $freshAsset->total_penyusutan);
        $this->assertEquals(2000000, $freshAsset->nilai_buku);
    }

    public function test_bulk_penyusutan_executes_multiple_assets(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Inventaris')->first();

        $asset1 = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Asset 1',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 1000000,
            'nilai_buku' => 1000000,
            'sumber_perolehan' => 'non_kas',
            'status' => 'aktif',
        ]);

        $asset2 = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Asset 2',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-01-01',
            'harga_perolehan' => 2000000,
            'nilai_buku' => 2000000,
            'sumber_perolehan' => 'non_kas',
            'status' => 'aktif',
        ]);

        $response = $this->postJson('/api/v1/assets/penyusutan/bulk', [
            'tanggal' => '2026-01-31',
            'items' => [
                ['asset_uid' => $asset1->uid, 'nominal' => 100000],
                ['asset_uid' => $asset2->uid, 'nominal' => 200000],
            ],
        ], $this->headers());

        $response->assertStatus(201);
        $this->assertEquals(2, $response->json('total_processed'));

        $this->assertEquals(900000, $asset1->fresh()->nilai_buku);
        $this->assertEquals(1800000, $asset2->fresh()->nilai_buku);
    }

    public function test_delete_asset_restores_cash_and_clears_gl(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Kendaraan')->first();

        $initialCash = $this->bankAccount->fresh()->saldo;

        $response = $this->postJson('/api/v1/assets', [
            'nama' => 'Motor Honda Vario',
            'asset_category_uid' => $category->uid,
            'kode_aset' => 'MTR-002',
            'tanggal_perolehan' => '2026-08-01',
            'harga_perolehan' => 20000000,
            'nilai_residu' => 2000000,
            'sumber_perolehan' => 'kas',
            'cash_account_uid' => $this->bankAccount->uid,
            'catatan' => 'Beli tunai',
        ]);

        $response->assertStatus(201);
        $assetUid = $response->json('data.uid');

        $this->assertEquals($initialCash - 20000000, $this->bankAccount->fresh()->saldo);

        // Delete asset
        $deleteResponse = $this->deleteJson("/api/v1/assets/{$assetUid}");
        $deleteResponse->assertStatus(200);

        $this->assertDatabaseMissing('assets', ['uid' => $assetUid]);
        $this->assertDatabaseMissing('cash_ledger', ['asset_uid' => $assetUid]);
        $this->assertDatabaseMissing('general_ledger', [
            'reference_type' => 'asset_acquisition',
            'reference_uid' => $assetUid,
        ]);

        // Cash balance should be restored
        $this->assertEquals($initialCash, $this->bankAccount->fresh()->saldo);
    }
}
