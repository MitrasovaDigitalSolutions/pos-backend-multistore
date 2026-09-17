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

class AssetSaleTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $admin;
    protected User $cashier;
    protected CashAccount $mainCash;
    protected CashAccount $bankAccount;
    protected CashAccount $registerCash;
    protected AssetCategory $inventarisCat;
    protected ChartOfAccount $revenueCoa;
    protected ChartOfAccount $expenseCoa;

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
            'nama' => 'Toko Pusat Asset Sale',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin POS',
            'username' => 'admin_asset_sale',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->admin->assignRole('admin');

        $this->cashier = User::create([
            'name' => 'Cashier POS',
            'username' => 'cashier_asset_sale',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->cashier->assignRole('kasir');

        $this->mainCash = CashAccount::firstOrCreate(
            ['tipe' => 'cash', 'store_uid' => $this->store->uid],
            ['nama' => 'Kas Utama', 'saldo' => 50000000, 'store_uid' => $this->store->uid]
        );
        $this->mainCash->update(['saldo' => 50000000, 'store_uid' => $this->store->uid]);

        $this->bankAccount = CashAccount::firstOrCreate(
            ['tipe' => 'bank', 'store_uid' => $this->store->uid],
            ['nama' => 'Bank BCA', 'saldo' => 100000000, 'store_uid' => $this->store->uid]
        );
        $this->bankAccount->update(['saldo' => 100000000, 'store_uid' => $this->store->uid]);

        $this->registerCash = CashAccount::create([
            'nama' => 'Kasir 1',
            'tipe' => 'register',
            'saldo' => 1000000,
            'store_uid' => $this->store->uid,
        ]);

        $this->inventarisCat = AssetCategory::where('nama', 'Inventaris')->firstOrFail();
        $this->revenueCoa = ChartOfAccount::where('kode', '4-2100')->firstOrFail(); // Pendapatan Lain-lain
        $this->expenseCoa = ChartOfAccount::where('kode', '5-6000')->firstOrFail(); // Beban Lain-lain
    }

    private function headers(): array
    {
        return ['X-Store-UID' => $this->store->uid];
    }

    private function createSampleAsset(int $harga = 10000000, int $susut = 6000000): Asset
    {
        $asset = Asset::create([
            'store_uid' => $this->store->uid,
            'nama' => 'Komputer Kasir Lama',
            'asset_category_uid' => $this->inventarisCat->uid,
            'kode_aset' => 'AST-PC-01',
            'tanggal_perolehan' => '2025-01-01',
            'harga_perolehan' => $harga,
            'nilai_residu' => 0,
            'akumulasi_penyusutan_awal' => 0,
            'total_penyusutan' => 0,
            'nilai_buku' => $harga,
            'sumber_perolehan' => 'non_kas',
            'offset_coa_uid' => ChartOfAccount::where('kode', '3-1000')->value('uid'),
            'status' => 'aktif',
        ]);

        if ($susut > 0) {
            AssetPenyusutan::create([
                'store_uid' => $this->store->uid,
                'asset_uid' => $asset->uid,
                'tanggal' => '2025-06-01',
                'nominal' => $susut,
                'nilai_buku_sebelum' => $harga,
                'nilai_buku_sesudah' => $harga - $susut,
                'keterangan' => 'Penyusutan periodik',
            ]);
            $asset->update([
                'total_penyusutan' => $susut,
                'nilai_buku' => $harga - $susut,
                'status' => ($harga - $susut <= 0) ? 'habis_susut' : 'aktif',
            ]);
        }

        return $asset->fresh();
    }

    public function test_sell_asset_with_gain_balances_gl_and_updates_cash(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 6000000); // Nilai buku: 4.000.000
        $initialCash = $this->mainCash->fresh()->saldo;

        $response = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 5000000, // Untung 1.000.000
            'cash_account_uid' => $this->mainCash->uid,
            'offset_coa_uid' => $this->revenueCoa->uid,
            'catatan' => 'Dijual ke pihak ketiga',
        ], $this->headers());

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'dijual')
            ->assertJsonPath('data.nominal_jual', 5000000)
            ->assertJsonPath('data.nilai_buku_saat_jual', 4000000)
            ->assertJsonPath('data.selisih_jual', 1000000);

        // Kas bertambah
        $this->assertEquals($initialCash + 5000000, $this->mainCash->fresh()->saldo);

        // Verifikasi GL ter-post & seimbang (balance)
        $glEntries = GeneralLedger::where('reference_type', 'asset_sale')
            ->where('reference_uid', $asset->uid)
            ->get();

        $this->assertNotEmpty($glEntries);
        $totalDebit = (float) $glEntries->sum('debit');
        $totalCredit = (float) $glEntries->sum('credit');
        $this->assertEquals($totalDebit, $totalCredit);
        $this->assertEquals(15000000, $totalDebit); // 10jt (Akum) + 5jt (Kas) = 15jt

        // Pastikan balance_reference_uid terisi
        $this->assertTrue($glEntries->every(fn ($e) => $e->balance_reference_uid !== null));
    }

    public function test_sell_asset_with_loss_balances_gl(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 6000000); // Nilai buku: 4.000.000
        $initialBank = $this->bankAccount->fresh()->saldo;

        $response = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 3000000, // Rugi 1.000.000
            'cash_account_uid' => $this->bankAccount->uid,
            'offset_coa_uid' => $this->expenseCoa->uid,
            'catatan' => 'Dijual murah',
        ], $this->headers());

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'dijual')
            ->assertJsonPath('data.nominal_jual', 3000000)
            ->assertJsonPath('data.nilai_buku_saat_jual', 4000000)
            ->assertJsonPath('data.selisih_jual', -1000000);

        $this->assertEquals($initialBank + 3000000, $this->bankAccount->fresh()->saldo);

        $glEntries = GeneralLedger::where('reference_type', 'asset_sale')
            ->where('reference_uid', $asset->uid)
            ->get();

        $this->assertNotEmpty($glEntries);
        $totalDebit = (float) $glEntries->sum('debit');
        $totalCredit = (float) $glEntries->sum('credit');
        $this->assertEquals($totalDebit, $totalCredit);
        $this->assertEquals(14000000, $totalDebit); // 10jt (Akum) + 3jt (Kas) + 1jt (Beban Rugi) = 14jt
    }

    public function test_sell_asset_at_breakeven_without_offset_coa(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 6000000); // Nilai buku: 4.000.000

        $response = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 4000000, // Impas (selisih 0)
            'cash_account_uid' => $this->mainCash->uid,
            'offset_coa_uid' => null,
        ], $this->headers());

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'dijual')
            ->assertJsonPath('data.selisih_jual', 0);

        $glEntries = GeneralLedger::where('reference_type', 'asset_sale')
            ->where('reference_uid', $asset->uid)
            ->get();

        $totalDebit = (float) $glEntries->sum('debit');
        $totalCredit = (float) $glEntries->sum('credit');
        $this->assertEquals($totalDebit, $totalCredit);
        $this->assertEquals(14000000, $totalDebit); // 10jt (Akum) + 4jt (Kas) = 14jt
    }

    public function test_sell_fully_depreciated_asset(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 10000000); // Nilai buku: 0
        $this->assertEquals('habis_susut', $asset->status);

        $response = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 1500000,
            'cash_account_uid' => $this->mainCash->uid,
            'offset_coa_uid' => $this->revenueCoa->uid,
        ], $this->headers());

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'dijual')
            ->assertJsonPath('data.nilai_buku_saat_jual', 0)
            ->assertJsonPath('data.selisih_jual', 1500000);

        $glEntries = GeneralLedger::where('reference_type', 'asset_sale')
            ->where('reference_uid', $asset->uid)
            ->get();

        $totalDebit = (float) $glEntries->sum('debit');
        $totalCredit = (float) $glEntries->sum('credit');
        $this->assertEquals($totalDebit, $totalCredit);
        $this->assertEquals(11500000, $totalDebit); // 10jt (Akum) + 1.5jt (Kas) = 11.5jt
    }

    public function test_validation_rejects_wrong_coa_types(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 6000000); // Nilai buku: 4.000.000

        // Jual untung tapi pilih akun beban
        $resGainWithExpense = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 5000000,
            'cash_account_uid' => $this->mainCash->uid,
            'offset_coa_uid' => $this->expenseCoa->uid,
        ], $this->headers());
        $resGainWithExpense->assertStatus(422)
            ->assertJsonValidationErrors(['offset_coa_uid']);

        // Jual rugi tapi pilih akun pendapatan
        $resLossWithRevenue = $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 3000000,
            'cash_account_uid' => $this->mainCash->uid,
            'offset_coa_uid' => $this->revenueCoa->uid,
        ], $this->headers());
        $resLossWithRevenue->assertStatus(422)
            ->assertJsonValidationErrors(['offset_coa_uid']);
    }

    public function test_sold_asset_cannot_be_depreciated_or_modified(): void
    {
        Sanctum::actingAs($this->admin);

        $asset = $this->createSampleAsset(10000000, 6000000);

        $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-10',
            'nominal_jual' => 4000000,
            'cash_account_uid' => $this->mainCash->uid,
        ], $this->headers())->assertStatus(200);

        // Coba jual lagi
        $this->postJson("/api/v1/assets/{$asset->uid}/sell", [
            'tanggal_jual' => '2026-09-11',
            'nominal_jual' => 1000000,
            'cash_account_uid' => $this->mainCash->uid,
        ], $this->headers())->assertStatus(422);

        // Coba susutkan
        $this->postJson("/api/v1/assets/{$asset->uid}/penyusutan", [
            'tanggal' => '2026-09-11',
            'nominal' => 500000,
        ], $this->headers())->assertStatus(422);

        // Coba update
        $this->putJson("/api/v1/assets/{$asset->uid}", [
            'nama' => 'Nama Baru Gagal',
        ], $this->headers())->assertStatus(422);

        // Coba hapus
        $this->deleteJson("/api/v1/assets/{$asset->uid}", [], $this->headers())
            ->assertStatus(422);
    }
}
