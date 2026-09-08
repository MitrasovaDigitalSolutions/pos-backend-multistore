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

class AssetFinancialReportIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected Store $store;
    protected User $manager;
    protected CashAccount $bankAccount;

    private function flattenTree(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $children = $item['children'] ?? [];
            unset($item['children']);
            $result[] = $item;
            if (!empty($children)) {
                $result = array_merge($result, $this->flattenTree($children));
            }
        }
        return $result;
    }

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

        $this->manager = User::create([
            'name' => 'Manager Store',
            'username' => 'manager_report',
            'password' => bcrypt('password'),
            'status' => 'active',
            'store_uid' => $this->store->uid,
        ]);
        $this->manager->assignRole('manajer_toko');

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

    public function test_asset_and_penyusutan_appear_in_balance_sheet_and_general_ledger(): void
    {
        Sanctum::actingAs($this->manager);

        $category = AssetCategory::where('nama', 'Gedung')->first();

        // 1. Perolehan Gedung: 50.000.000 via Bank
        $resAsset = $this->postJson('/api/v1/assets', [
            'nama' => 'Gedung Kantor',
            'asset_category_uid' => $category->uid,
            'tanggal_perolehan' => '2026-08-01',
            'harga_perolehan' => 50000000,
            'nilai_residu' => 5000000,
            'sumber_perolehan' => 'kas',
            'cash_account_uid' => $this->bankAccount->uid,
        ], $this->headers());
        $resAsset->assertStatus(201);
        $assetUid = $resAsset->json('data.uid');

        // 2. Susutkan Gedung: 1.000.000
        $resPys = $this->postJson("/api/v1/assets/{$assetUid}/penyusutan", [
            'tanggal' => '2026-08-31',
            'nominal' => 1000000,
            'keterangan' => 'Penyusutan Gedung Agustus',
        ], $this->headers());
        $resPys->assertStatus(201);

        // 3. Cek General Ledger API / Buku Besar
        $resLedger = $this->getJson('/api/v1/reports/general-ledger?chart_of_account_uid=' . $category->coa_asset_uid, $this->headers());
        $resLedger->assertStatus(200);

        $this->assertTrue(collect($resLedger->json('data'))->contains(function ($row) {
            return $row['debit'] == 50000000 && $row['reference_type'] === 'asset_acquisition';
        }));

        $resLedgerSusut = $this->getJson('/api/v1/reports/general-ledger?chart_of_account_uid=' . $category->coa_akumulasi_penyusutan_uid, $this->headers());
        $resLedgerSusut->assertStatus(200);
        $this->assertTrue(collect($resLedgerSusut->json('data'))->contains(function ($row) {
            return $row['credit'] == 1000000 && $row['reference_type'] === 'asset_penyusutan';
        }));

        // 4. Cek Neraca (Balance Sheet)
        $resBalanceSheet = $this->getJson('/api/v1/reports/balance-sheet?as_of_date=2026-08-31', $this->headers());
        $resBalanceSheet->assertStatus(200);
        $assets = collect($this->flattenTree($resBalanceSheet->json('data.assets.items')));

        // Gedung (1-1700) = 50.000.000 (dari AssetCategorySeeder)
        $gedungCoa = ChartOfAccount::find($category->coa_asset_uid);
        $this->assertNotNull($gedungCoa);
        $gedungAsset = $assets->firstWhere('kode', $gedungCoa->kode);
        $this->assertNotNull($gedungAsset, "CoA Gedung {$gedungCoa->kode} not found in balance sheet assets: " . json_encode($assets));
        $this->assertEquals(50000000, $gedungAsset['amount']);

        // Akumulasi Penyusutan Gedung (1-1790) = kredit 1.000.000 -> amount = 1.000.000 (saldo_normal kredit)
        $akumulasiCoa = ChartOfAccount::find($category->coa_akumulasi_penyusutan_uid);
        $gedungAkumulasi = $assets->firstWhere('kode', $akumulasiCoa->kode);
        $this->assertNotNull($gedungAkumulasi, "CoA Akumulasi {$akumulasiCoa->kode} not found in balance sheet assets: " . json_encode($assets));
        $this->assertEquals(1000000, $gedungAkumulasi['credit']);
    }
}
