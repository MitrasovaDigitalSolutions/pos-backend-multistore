<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PricingCostComponentMapping;
use App\Models\Product;
use App\Models\ProductPriceRecommendation;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PriceRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $admin;
    private CashAccount $cashAccount;
    private ChartOfAccount $expenseCoa;

    private ExpenseCategory $catJahit;
    private ExpenseCategory $catSablon;
    private ExpenseCategory $catBordir;
    private ExpenseCategory $catListrik;
    private ExpenseCategory $catGaji;
    private ExpenseCategory $catSewa;
    private ExpenseCategory $catPacking;
    private ExpenseCategory $catMesin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);
        $this->seed(UnitSeeder::class);

        $this->store = Store::create([
            'uid' => (string) Str::uuid(),
            'nama' => 'Konveksi Pusat Bandung',
            'is_active' => true,
            'is_central' => true,
        ]);

        $this->admin = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin Konveksi',
            'username' => 'admin_konveksi_' . uniqid(),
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
            'saldo' => 100000000,
        ]);

        $this->expenseCoa = ChartOfAccount::create([
            'kode' => '5-6600',
            'nama' => 'Beban Biaya Langsung & Operasional',
            'tipe' => 'expense',
            'saldo_normal' => 'debit',
        ]);

        $this->catJahit = $this->makeExpenseCategory('Upah Jahit & Obras');
        $this->catSablon = $this->makeExpenseCategory('Sablon & Finishing');
        $this->catBordir = $this->makeExpenseCategory('Bordir & Resleting');
        $this->catListrik = $this->makeExpenseCategory('Listrik, Air & Gas', true);
        $this->catGaji = $this->makeExpenseCategory('Gaji Admin & QC', true);
        $this->catSewa = $this->makeExpenseCategory('Sewa Workshop Bulanan', true);
        $this->catPacking = $this->makeExpenseCategory('Perlengkapan Packing');
        $this->catMesin = $this->makeExpenseCategory('Pembelian Mesin & Aset Tetap');
    }

    private function makeExpenseCategory(string $nama, bool $recurring = false): ExpenseCategory
    {
        return ExpenseCategory::create([
            'store_uid' => $this->store->uid,
            'nama' => $nama,
            'is_recurring' => $recurring,
            'chart_of_account_uid' => $this->expenseCoa->uid,
        ]);
    }

    private function makeProduct(string $nama, bool $isRaw, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'store_uid' => $this->store->uid,
            'nama' => $nama,
            'barcode' => 'SKU-' . Str::random(6),
            'tipe_produk' => 'standar',
            'status' => 'active',
            'is_jasa' => false,
            'is_raw_material' => $isRaw,
            'stok' => 0,
            'harga_beli' => 0,
            'harga_beli_avg' => 0,
            'harga_jual' => $isRaw ? 0 : 50000,
            'margin' => 0,
            'satuan' => $isRaw ? 'Kg' : 'Pcs',
        ], $overrides));
    }

    private function mapDefaultCategories(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/price-recommendations/cost-mappings', [
                'mappings' => [
                    ['expense_category_uid' => $this->catJahit->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST],
                    ['expense_category_uid' => $this->catSablon->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST],
                    ['expense_category_uid' => $this->catBordir->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_DIRECT_BATCH_COST],
                    ['expense_category_uid' => $this->catListrik->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                    ['expense_category_uid' => $this->catGaji->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                    ['expense_category_uid' => $this->catSewa->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                    ['expense_category_uid' => $this->catPacking->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                ],
            ])
            ->assertStatus(200);
    }

    private function completeBatch(string $date, Product $material, float $matQty, Product $output, float $outQty, int $hppSatuan, array $additionalCosts): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/productions', [
                'tanggal_mulai' => $date,
                'tanggal_selesai' => $date,
                'metode_alokasi' => 'sales_value',
                'cash_account_uid' => $this->cashAccount->uid,
                'status' => 'completed',
                'materials' => [
                    ['product_uid' => $material->uid, 'kuantitas' => $matQty],
                ],
                'additional_costs' => $additionalCosts,
                'outputs' => [
                    [
                        'product_uid' => $output->uid,
                        'kuantitas' => $outQty,
                        'reject_kuantitas' => 0,
                        'hpp_satuan' => $hppSatuan,
                    ],
                ],
            ])
            ->assertStatus(201);
    }

    private function recordExpense(ExpenseCategory $cat, int $amount, string $date): void
    {
        Expense::create([
            'expense_category_uid' => $cat->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => $amount,
            'tanggal' => $date,
            'user_uid' => $this->admin->uid,
            'status' => 'paid',
        ]);
    }

    public function test_cost_mapping_board_sync_unique_layer_and_cache_invalidation(): void
    {
        $kaos = $this->makeProduct('Kaos Polos', false, ['harga_beli' => 30000, 'harga_beli_avg' => 30000, 'harga_jual' => 50000]);

        $resCalc = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/calculate")
            ->assertStatus(200);
        $snapUid = $resCalc->json('data.recommendation.uid');

        $this->mapDefaultCategories();

        // Snapshot calculated sebelumnya harus kadaluarsa setelah pemetaan berubah
        $snap = ProductPriceRecommendation::find($snapUid);
        $this->assertTrue($snap->expires_at->lessThanOrEqualTo(now()));

        // Pindahkan catPacking dari monthly_overhead ke raw_material_hpp (atomic upsert, tidak duplikat)
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/price-recommendations/cost-mappings', [
                'mappings' => [
                    ['expense_category_uid' => $this->catPacking->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_RAW_MATERIAL_HPP],
                ],
            ])
            ->assertStatus(200);

        $this->assertEquals(1, PricingCostComponentMapping::withoutGlobalScope('store')->where('expense_category_uid', $this->catPacking->uid)->count());

        // Kembalikan catMesin tetap unassigned, lalu lepaskan catPacking ke unassigned (null)
        $resBoard = $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/price-recommendations/cost-mappings', [
                'mappings' => [
                    ['expense_category_uid' => $this->catPacking->uid, 'cost_component' => null],
                ],
            ])
            ->assertStatus(200);

        $this->assertEquals(6, $resBoard->json('data.summary.assigned_count'));
        $this->assertEquals(2, $resBoard->json('data.summary.unassigned_count'));
    }

    public function test_golden_fixture_three_periods_and_hybrid_vs_flat_allocation(): void
    {
        $this->mapDefaultCategories();

        $kainKaos = $this->makeProduct('Kain Combed 24s Maroon', true, ['stok' => 5000, 'harga_beli' => 29057, 'harga_beli_avg' => 29057]);
        $kainHoodie = $this->makeProduct('Fleece Cotton', true, ['stok' => 5000, 'harga_beli' => 72000, 'harga_beli_avg' => 72000]);

        $kaos = $this->makeProduct('Kaos Combed 24s Maroon - M', false, ['harga_beli' => 29057, 'harga_beli_avg' => 29057, 'harga_jual' => 50000, 'margin' => 72.08]);
        $hoodie = $this->makeProduct('Jaket Hoodie Fleece - L', false, ['harga_beli' => 72000, 'harga_beli_avg' => 72000, 'harga_jual' => 145000, 'margin' => 101.39]);

        // === PERIODE 1: Des 2026 (Baseline) ===
        $this->completeBatch('2026-12-18', $kainKaos, 800, $kaos, 800, 29057, [
            ['expense_category_uid' => $this->catJahit->uid, 'nominal' => 3160000],
            ['expense_category_uid' => $this->catSablon->uid, 'nominal' => 1000000],
        ]);
        $this->completeBatch('2026-12-18', $kainHoodie, 200, $hoodie, 200, 72000, [
            ['expense_category_uid' => $this->catBordir->uid, 'nominal' => 3600000],
        ]);
        $this->recordExpense($this->catListrik, 1200000, '2026-12-18');
        $this->recordExpense($this->catGaji, 3500000, '2026-12-18');
        $this->recordExpense($this->catSewa, 2000000, '2026-12-18');
        $this->recordExpense($this->catPacking, 300000, '2026-12-18');
        $this->recordExpense($this->catMesin, 8500000, '2026-12-18'); // Capex unassigned -> dikecualikan

        $resP1 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/calculate", ['as_of_date' => '2026-12-18'])
            ->assertStatus(200);

        $resP1->assertJsonPath('data.recommendation.total_store_production_qty', 1000)
            ->assertJsonPath('data.recommendation.raw_material_hpp', 29057)
            ->assertJsonPath('data.recommendation.direct_production_cost_per_unit', 5200)
            ->assertJsonPath('data.recommendation.general_overhead_per_unit', 7000)
            ->assertJsonPath('data.recommendation.full_cost_per_unit', 41257)
            ->assertJsonPath('data.recommendation.actual_net_margin_percent', 21.19)
            ->assertJsonPath('data.recommendation.target_margin_percent', 21.19)
            ->assertJsonPath('data.recommendation.recommended_selling_price', 50000)
            ->assertJsonPath('data.recommendation.action_suggestion', 'stable');

        // Bukti Hybrid: Hoodie menghitung biaya bordirnya sendiri (Rp 18.000), bukan subsidi silang ke Kaos
        $resHoodie = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$hoodie->uid}/price-recommendation/calculate", ['as_of_date' => '2026-12-18'])
            ->assertStatus(200);

        $resHoodie->assertJsonPath('data.recommendation.direct_production_cost_per_unit', 18000)
            ->assertJsonPath('data.recommendation.general_overhead_per_unit', 7000)
            ->assertJsonPath('data.recommendation.full_cost_per_unit', 97000);

        // === PERIODE 2: Jan 2027 (Biaya Naik, Volume Turun 900 pcs) ===
        $kaos->refresh();
        $kaos->update(['stok' => 0]);
        $this->completeBatch('2027-01-18', $kainKaos, 720, $kaos, 720, 30208, [
            ['expense_category_uid' => $this->catJahit->uid, 'nominal' => 3480000],
            ['expense_category_uid' => $this->catSablon->uid, 'nominal' => 696000],
        ]);
        $this->completeBatch('2027-01-18', $kainHoodie, 180, $hoodie, 180, 72000, [
            ['expense_category_uid' => $this->catBordir->uid, 'nominal' => 3240000],
        ]);
        $this->recordExpense($this->catListrik, 1250000, '2027-01-18');
        $this->recordExpense($this->catGaji, 3650000, '2027-01-18');
        $this->recordExpense($this->catSewa, 2000000, '2027-01-18');
        $this->recordExpense($this->catPacking, 300000, '2027-01-18');

        $resP2 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/calculate", ['as_of_date' => '2027-01-18'])
            ->assertStatus(200);

        $resP2->assertJsonPath('data.recommendation.total_store_production_qty', 900)
            ->assertJsonPath('data.recommendation.raw_material_hpp', 30208)
            ->assertJsonPath('data.recommendation.direct_production_cost_per_unit', 5800)
            ->assertJsonPath('data.recommendation.general_overhead_per_unit', 8000)
            ->assertJsonPath('data.recommendation.full_cost_per_unit', 44008)
            ->assertJsonPath('data.recommendation.previous_raw_material_hpp', 29057)
            ->assertJsonPath('data.recommendation.previous_full_cost_per_unit', 41257)
            ->assertJsonPath('data.recommendation.actual_net_margin_percent', 13.62)
            ->assertJsonPath('data.recommendation.target_margin_percent', 21.19)
            ->assertJsonPath('data.recommendation.raw_recommended_price', 53333)
            ->assertJsonPath('data.recommendation.recommended_selling_price', 53500)
            ->assertJsonPath('data.recommendation.action_suggestion', 'increase');

        // Terapkan harga P2 (Rp 53.500) sebelum masuk P3
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/apply", [
                'recommendation_uid' => $resP2->json('data.recommendation.uid'),
            ])
            ->assertStatus(200);

        // === PERIODE 3: Feb 2027 (Biaya Turun, Volume Naik 1.250 pcs) ===
        $kaos->refresh();
        $kaos->update(['stok' => 0]);
        $this->completeBatch('2027-02-18', $kainKaos, 1000, $kaos, 1000, 28500, [
            ['expense_category_uid' => $this->catJahit->uid, 'nominal' => 4200000],
            ['expense_category_uid' => $this->catSablon->uid, 'nominal' => 800000],
        ]);
        $this->completeBatch('2027-02-18', $kainHoodie, 250, $hoodie, 250, 72000, [
            ['expense_category_uid' => $this->catBordir->uid, 'nominal' => 4500000],
        ]);
        $this->recordExpense($this->catListrik, 1200000, '2027-02-18');
        $this->recordExpense($this->catGaji, 3500000, '2027-02-18');
        $this->recordExpense($this->catSewa, 2000000, '2027-02-18');
        $this->recordExpense($this->catPacking, 300000, '2027-02-18');

        $resP3 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/calculate", ['as_of_date' => '2027-02-18'])
            ->assertStatus(200);

        $resP3->assertJsonPath('data.recommendation.total_store_production_qty', 1250)
            ->assertJsonPath('data.recommendation.raw_material_hpp', 28500)
            ->assertJsonPath('data.recommendation.direct_production_cost_per_unit', 5000)
            ->assertJsonPath('data.recommendation.general_overhead_per_unit', 5600)
            ->assertJsonPath('data.recommendation.full_cost_per_unit', 39100)
            ->assertJsonPath('data.recommendation.current_selling_price', 53500)
            ->assertJsonPath('data.recommendation.actual_net_margin_percent', 36.83)
            ->assertJsonPath('data.recommendation.target_margin_percent', 21.19)
            ->assertJsonPath('data.recommendation.raw_recommended_price', 47385)
            ->assertJsonPath('data.recommendation.recommended_selling_price', 47500)
            ->assertJsonPath('data.recommendation.action_suggestion', 'decrease');
    }

    public function test_two_margin_modes_and_high_master_margin_safeguard(): void
    {
        $this->mapDefaultCategories();
        $today = now()->toDateString();

        $kain = $this->makeProduct('Kain Baru', true, ['stok' => 2000, 'harga_beli' => 30000, 'harga_beli_avg' => 30000]);
        $produkBaru = $this->makeProduct('Kaos Produk Baru', false, [
            'harga_beli' => 30000,
            'harga_beli_avg' => 30000,
            'harga_jual' => 45000,
            'margin' => 50.00,
        ]);

        // Produksi 1.000 pcs (tanpa biaya langsung) + Biaya Bulanan 5.000.000 (= Rp 5.000/pcs -> Full Cost Rp 35.000)
        $this->completeBatch($today, $kain, 1000, $produkBaru, 1000, 30000, []);
        $this->recordExpense($this->catSewa, 5000000, $today);

        // Mode 1 (preserve_net_margin): Full Cost 35.000 vs harga 45.000 (28,57%) -> tetap Rp 45.000
        $resMode1 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$produkBaru->uid}/price-recommendation/calculate", [
                'margin_mode' => 'preserve_net_margin',
            ])
            ->assertStatus(200);

        $resMode1->assertJsonPath('data.recommendation.full_cost_per_unit', 35000)
            ->assertJsonPath('data.recommendation.actual_net_margin_percent', 28.57)
            ->assertJsonPath('data.recommendation.recommended_selling_price', 45000)
            ->assertJsonPath('data.recommendation.action_suggestion', 'stable');

        // Mode 2 (apply_master_margin): Full Cost 35.000 × (1 + 50%) = Rp 52.500
        $resMode2 = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$produkBaru->uid}/price-recommendation/calculate", [
                'margin_mode' => 'apply_master_margin',
            ])
            ->assertStatus(200);

        $resMode2->assertJsonPath('data.recommendation.target_margin_percent', 50)
            ->assertJsonPath('data.recommendation.recommended_selling_price', 52500)
            ->assertJsonPath('data.recommendation.action_suggestion', 'increase');

        // Safeguard >25% bila Mode 2 dipakai di produk bermargin kotor tinggi (72,08%) + tambahan biaya bulanan besar
        $produkLama = $this->makeProduct('Kaos Margin Tinggi', false, [
            'harga_beli' => 29057,
            'harga_beli_avg' => 29057,
            'harga_jual' => 50000,
            'margin' => 72.08,
        ]);
        $this->completeBatch($today, $kain, 100, $produkLama, 1000, 29057, []);
        $this->recordExpense($this->catGaji, 15000000, $today);

        $resSpike = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$produkLama->uid}/price-recommendation/calculate", [
                'margin_mode' => 'apply_master_margin',
            ])
            ->assertStatus(200);

        $warningCodes = array_column($resSpike->json('data.recommendation.warnings_json') ?? [], 'code');
        $this->assertContains('high_master_margin_warning', $warningCodes);
    }

    public function test_stability_threshold_deadband_and_advisory_manual_apply(): void
    {
        $this->mapDefaultCategories();
        $today = now()->toDateString();

        $kain = $this->makeProduct('Kain Katun', true, ['stok' => 2000, 'harga_beli' => 42100, 'harga_beli_avg' => 42100]);
        $polo = $this->makeProduct('Kaos Polo Pique - XL', false, [
            'harga_beli' => 42100,
            'harga_beli_avg' => 42100,
            'harga_jual' => 75000,
        ]);

        // Full cost = 42.100 + 6.200 + 8.000 = 56.300; target margin 34.0% -> raw 75.442 -> bulat 500 = 75.500 (selisih +500 < threshold 1000)
        $this->completeBatch($today, $kain, 1000, $polo, 1000, 42100, [
            ['expense_category_uid' => $this->catJahit->uid, 'nominal' => 6200000],
        ]);
        $this->recordExpense($this->catListrik, 8000000, $today);

        $resThreshold = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$polo->uid}/price-recommendation/calculate", [
                'target_margin_percent' => 34.0,
                'min_change_threshold' => 1000,
            ])
            ->assertStatus(200);

        $resThreshold->assertJsonPath('data.recommendation.recommended_selling_price', 75500)
            ->assertJsonPath('data.recommendation.price_delta', 500)
            ->assertJsonPath('data.recommendation.action_suggestion', 'stable');
        $codes = array_column($resThreshold->json('data.recommendation.warnings_json') ?? [], 'code');
        $this->assertContains('within_stability_threshold', $codes);

        // Kantor tetap bebas ketik harga jual final manual (mis. 74.000 untuk menjaga persaingan)
        $snapUid = $resThreshold->json('data.recommendation.uid');
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/products/{$polo->uid}/price-recommendation/apply", [
                'recommendation_uid' => $snapUid,
                'final_selling_price' => 74000,
                'catatan' => 'Keputusan kantor menjaga harga promo',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.applied_selling_price', 74000)
            ->assertJsonPath('data.recommendation.status', 'applied');

        $polo->refresh();
        $this->assertEquals(74000, (int) $polo->harga_jual);

        $this->assertDatabaseHas('product_price_logs', [
            'product_uid' => $polo->uid,
            'harga_jual_lama' => 75000,
            'harga_jual_baru' => 74000,
            'sumber' => 'price_recommendation',
            'referensi_uid' => $snapUid,
        ]);
    }

    public function test_edge_cases_cache_radar_bulk_and_history(): void
    {
        $this->mapDefaultCategories();
        $today = now();
        $todayStr = $today->toDateString();

        $kaos = $this->makeProduct('Celana Chino Twill', false, [
            'harga_beli' => 64000,
            'harga_beli_avg' => 64000,
            'harga_jual' => 110000,
        ]);
        $this->recordExpense($this->catSewa, 7200000, $todayStr);

        // 0 produksi di toko -> hold + insufficient_production_data (tanpa DivisionByZero)
        $resZero = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/products/{$kaos->uid}/price-recommendation")
            ->assertStatus(200);

        $resZero->assertJsonPath('data.cache_hit', false)
            ->assertJsonPath('data.recommendation.action_suggestion', 'hold')
            ->assertJsonPath('data.recommendation.recommended_selling_price', 110000);
        $this->assertContains('insufficient_production_data', array_column($resZero->json('data.recommendation.warnings_json') ?? [], 'code'));

        // Pemanggilan kedua tanpa ?refresh=true harus hit cache
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/products/{$kaos->uid}/price-recommendation")
            ->assertStatus(200)
            ->assertJsonPath('data.cache_hit', true);

        // Simulasikan lonjakan abnormal_overhead_spike: bulan lalu produksi 2.000 pcs, 30h terakhir turun jadi 100 pcs
        $kain = $this->makeProduct('Kain Twill', true, ['stok' => 5000, 'harga_beli' => 64000, 'harga_beli_avg' => 64000]);
        $this->completeBatch($today->copy()->subDays(55)->toDateString(), $kain, 1000, $kaos, 2000, 64000, []);
        $this->completeBatch($todayStr, $kain, 100, $kaos, 100, 64000, []);

        $resSpike = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/products/{$kaos->uid}/price-recommendation?refresh=true")
            ->assertStatus(200)
            ->assertJsonPath('data.cache_hit', false);

        $this->assertContains('abnormal_overhead_spike', array_column($resSpike->json('data.recommendation.warnings_json') ?? [], 'code'));

        // Radar, calculate-bulk, dan history
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/price-recommendations/calculate-bulk')
            ->assertStatus(200)
            ->assertJsonPath('data.recalculated_count', 1);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/price-recommendations')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_products', 1);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/products/{$kaos->uid}/price-recommendations/history")
            ->assertStatus(200);
    }

    public function test_multistore_mode_isolates_mappings_recommendations_and_price_logs(): void
    {
        Config::set('multistore.enabled', true);

        try {
            $storeB = Store::create([
                'uid' => (string) Str::uuid(),
                'nama' => 'Konveksi Cabang Surabaya',
                'is_active' => true,
                'is_central' => false,
            ]);
            $this->admin->stores()->attach($storeB->uid);

            AppSetting::updateOrCreate(
                ['key' => AppSetting::BRANCH_CAN_EDIT_PRODUCT_PRICE, 'store_uid' => null],
                ['value' => 'true', 'group_name' => 'branch_policy', 'value_type' => 'string']
            );

            $catStoreA = new ExpenseCategory([
                'nama' => 'Sewa Cabang Pusat A',
                'is_recurring' => true,
                'chart_of_account_uid' => $this->expenseCoa->uid,
            ]);
            $catStoreA->store_uid = $this->store->uid;
            $catStoreA->saveQuietly();

            $catStoreB = new ExpenseCategory([
                'nama' => 'Sewa Cabang Surabaya',
                'is_recurring' => true,
                'chart_of_account_uid' => $this->expenseCoa->uid,
            ]);
            $catStoreB->store_uid = $storeB->uid;
            $catStoreB->saveQuietly();

            $kainA = $this->makeProduct('Kain Store A', true, ['harga_beli' => 30000, 'harga_beli_avg' => 30000]);
            $kainA->stockPriceRecord($this->store->uid)->update(['stok' => 1000]);

            $kaos = $this->makeProduct('Kaos Multi Store', false, ['harga_beli' => 30000, 'harga_beli_avg' => 30000, 'harga_jual' => 50000]);
            $kaos->stockPriceRecord($this->store->uid)->update(['harga_beli' => 30000, 'harga_beli_avg' => 30000, 'harga_jual' => 50000]);
            $kaos->stockPriceRecord($storeB->uid)->update(['harga_beli' => 32000, 'harga_beli_avg' => 32000, 'harga_jual' => 55000]);

            // Mapping Toko A dan Toko B terisolasi
            $this->actingAs($this->admin, 'sanctum')
                ->withHeader('X-Store-UID', $this->store->uid)
                ->putJson('/api/v1/price-recommendations/cost-mappings', [
                    'mappings' => [
                        ['expense_category_uid' => $catStoreA->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                    ],
                ])
                ->assertStatus(200);

            $this->actingAs($this->admin, 'sanctum')
                ->withHeader('X-Store-UID', $storeB->uid)
                ->putJson('/api/v1/price-recommendations/cost-mappings', [
                    'mappings' => [
                        ['expense_category_uid' => $catStoreB->uid, 'cost_component' => PricingCostComponentMapping::COMPONENT_MONTHLY_OVERHEAD],
                    ],
                ])
                ->assertStatus(200);

            $today = now()->toDateString();
            $this->actingAs($this->admin, 'sanctum')
                ->withHeader('X-Store-UID', $this->store->uid)
                ->postJson("/api/v1/products/{$kaos->uid}/price-recommendation/apply", [
                    'final_selling_price' => 54000,
                ])
                ->assertStatus(200)
                ->assertJsonPath('data.store_uid', $this->store->uid)
                ->assertJsonPath('data.applied_selling_price', 54000);

            $this->assertEquals(54000, (int) $kaos->stockPriceRecord($this->store->uid)->fresh()->harga_jual);
            $this->assertEquals(55000, (int) $kaos->stockPriceRecord($storeB->uid)->fresh()->harga_jual);

            $this->assertDatabaseHas('product_price_logs', [
                'product_uid' => $kaos->uid,
                'store_uid' => $this->store->uid,
                'harga_jual_lama' => 50000,
                'harga_jual_baru' => 54000,
                'sumber' => 'price_recommendation',
            ]);

            $boardB = $this->actingAs($this->admin, 'sanctum')
                ->withHeader('X-Store-UID', $storeB->uid)
                ->getJson('/api/v1/price-recommendations/cost-mappings?as_of_date=' . $today)
                ->assertStatus(200);
            $this->assertEquals(1, $boardB->json('data.summary.assigned_count'));
        } finally {
            Config::set('multistore.enabled', false);
        }
    }
}
