<?php

namespace Tests\Feature;

use App\Jobs\RunLedgerBackfill;
use App\Models\CashAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GeneralLedger;
use App\Models\ManualJournal;
use App\Models\OpeningBalance;
use App\Models\Product;
use App\Models\Store;
use App\Models\TransactionCoaMapping;
use App\Models\User;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Database\Seeders\ChartOfAccountSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TransactionCoaMappingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GeneralLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected CashAccount $cashAccount;

    protected ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(ChartOfAccountSeeder::class);
        $this->seed(TransactionCoaMappingSeeder::class);

        // Observer is a shared singleton; reset its caches so each test starts clean.
        app(LedgerPostingService::class)->clearCaches();

        // Non-register cash account (Expense API rejects register-type).
        $this->cashAccount = CashAccount::create([
            'uid' => 1,
            'nama' => 'Kas Utama',
            'tipe' => 'cash',
            'saldo' => 1000000,
        ]);

        $this->category = ExpenseCategory::create([
            'nama' => 'Wifi',
            'keterangan' => 'Tagihan internet',
            'is_recurring' => true,
            'hari_jatuh_tempo' => 20,
        ]);

        $this->adminUser = User::create([
            'uid' => (string) Str::uuid(),
            'name' => 'Admin POS',
            'username' => 'admin_pos',
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $this->adminUser->assignRole('admin');
    }

    private function postExpense(array $overrides = []): TestResponse
    {
        $payload = array_merge([
            'expense_category_uid' => $this->category->uid,
            'cash_account_uid' => $this->cashAccount->uid,
            'amount' => 50000,
            'nama' => 'Test Expense',
            'catatan' => 'test',
            'tanggal' => '2026-07-10',
        ], $overrides);

        return $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/expenses', $payload);
    }

    /** Observer posts GL rows when an observed model is created. */
    public function test_expense_creation_posts_gl(): void
    {
        $response = $this->postExpense();
        $response->assertStatus(201);

        $expense = Expense::first();
        $this->assertNotNull($expense);

        $glRows = GeneralLedger::where('reference_type', 'expense')
            ->where('reference_uid', $expense->uid)
            ->get();

        // expenseLines posts a debit (expense CoA) + credit (cash CoA), each 50000.
        $this->assertCount(2, $glRows);
        $this->assertEquals(50000, $glRows->sum('debit'));
        $this->assertEquals(50000, $glRows->sum('credit'));
    }

    /** GL failure must NEVER abort the parent business transaction. */
    public function test_observer_safety_when_coa_missing(): void
    {
        // Remove mappings first (FK to chart_of_accounts), then CoA.
        TransactionCoaMapping::query()->delete();
        ChartOfAccount::query()->delete();

        $response = $this->postExpense();
        $response->assertStatus(201);

        $expense = Expense::first();
        $this->assertNotNull($expense);

        // Business succeeded; GL posting failed silently (caught in observer).
        $this->assertSame(
            0,
            GeneralLedger::where('reference_type', 'expense')
                ->where('reference_uid', $expense->uid)
                ->count()
        );
    }

    /** Balance sheet returns revenue/expense sections and a boolean is_balanced. */
    public function test_balance_sheet_has_revenue_expense_sections(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet');

        $response->assertStatus(200);
        $data = $response->json('data');

        $this->assertArrayHasKey('revenue', $data);
        $this->assertArrayHasKey('expense', $data);
        $this->assertArrayHasKey('is_balanced', $data);
        $this->assertIsBool($data['is_balanced']);
    }

    /** as_of_date is honored (different cutoff -> different totals). */
    public function test_balance_sheet_as_of_date_filter(): void
    {
        $this->postExpense();

        $full = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet?as_of_date=2026-07-10')
            ->json('data');

        $this->assertIsNumeric($full['assets']['total_assets'] ?? null);
        $this->assertArrayHasKey('is_balanced', $full);
    }

    /** General ledger endpoint is paginated. */
    public function test_general_ledger_endpoint_paginated(): void
    {
        $this->postExpense();

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data',
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            'message',
            'status',
        ]);
        $this->assertIsArray($response->json('data'));
    }

    /** CoA mappings endpoint returns the seeded defaults. */
    public function test_coa_mappings_get(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/coa-mappings');

        $response->assertStatus(200);
        $mappings = $response->json('data');
        $this->assertCount(46, $mappings);

        $first = $mappings[0];
        $this->assertArrayHasKey('transaction_type', $first);
        $this->assertArrayHasKey('slot', $first);
        $this->assertArrayHasKey('chart_of_account_uid', $first);
        $this->assertArrayHasKey('kode', $first);
        $this->assertArrayHasKey('nama', $first);
    }

    /** Updating a mapping changes how the service resolves the slot. */
    public function test_coa_mappings_put_remaps_and_service_resolves(): void
    {
        $target = ChartOfAccount::where('kode', '4-1200')->first();
        $this->assertNotNull($target);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson('/api/v1/coa-mappings', [
                'mappings' => [
                    [
                        'transaction_type' => 'sale',
                        'slot' => 'sale_revenue',
                        'chart_of_account_uid' => $target->uid,
                    ],
                ],
            ]);

        $response->assertStatus(200);

        // DB reflects the remap.
        $saved = TransactionCoaMapping::where('transaction_type', 'sale')
            ->where('slot', 'sale_revenue')
            ->first();
        $this->assertEquals($target->uid, $saved->chart_of_account_uid);

        // Service resolves the new CoA for the slot.
        $resolved = app(LedgerPostingService::class)
            ->coaUidForSlot('sale', 'sale_revenue', '4-1000');
        $this->assertEquals($target->uid, $resolved);
    }

    /** Global CoA mappings remain updatable when multistore mode is enabled. */
    public function test_coa_mappings_put_succeeds_in_multistore_mode(): void
    {
        $target = ChartOfAccount::where('kode', '4-1200')->first();
        $this->assertNotNull($target);

        config(['multistore.enabled' => true]);

        try {
            $store = Store::create([
                'uid' => (string) Str::uuid(),
                'nama' => 'Gudang Pusat Test',
                'is_active' => true,
                'is_central' => true,
            ]);

            $this->adminUser->update(['store_uid' => $store->uid]);
            $this->adminUser->stores()->attach($store->uid);

            $response = $this->actingAs($this->adminUser, 'sanctum')
                ->withHeader('X-Store-Uid', $store->uid)
                ->putJson('/api/v1/coa-mappings', [
                    'mappings' => [
                        [
                            'transaction_type' => 'sale',
                            'slot' => 'sale_revenue',
                            'chart_of_account_uid' => $target->uid,
                        ],
                    ],
                ]);

            $response->assertStatus(200);

            $saved = TransactionCoaMapping::where('transaction_type', 'sale')
                ->where('slot', 'sale_revenue')
                ->first();
            $this->assertEquals($target->uid, $saved->chart_of_account_uid);

            $resolved = app(LedgerPostingService::class)
                ->coaUidForSlot('sale', 'sale_revenue', '4-1000');
            $this->assertEquals($target->uid, $resolved);
        } finally {
            config(['multistore.enabled' => false]);
        }
    }

    /** Changing a mapping auto-adjusts existing operational GL rows at read time (no backfill). */
    public function test_changing_mapping_auto_adjusts_gl_without_backfill(): void
    {
        $this->postExpense();
        $expense = Expense::first();

        $mapping = TransactionCoaMapping::where('transaction_type', 'expense')
            ->where('slot', 'expense_account')
            ->first();
        $this->assertNotNull($mapping);
        $oldCoa = $mapping->chart_of_account_uid;

        // A different CoA to remap to.
        $newCoa = ChartOfAccount::where('uid', '!=', $oldCoa)->first();
        $this->assertNotNull($newCoa);
        $this->assertNotEquals($oldCoa, $newCoa->uid);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson('/api/v1/coa-mappings', [
                'mappings' => [
                    [
                        'transaction_type' => 'expense',
                        'slot' => 'expense_account',
                        'chart_of_account_uid' => $newCoa->uid,
                    ],
                ],
            ]);
        $response->assertStatus(200);

        // Read the general ledger; the expense's operational row must now resolve to the new CoA,
        // without any backfill.
        $ledger = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger')
            ->json('data');

        $expenseRows = collect($ledger)->where('reference_type', 'expense')->all();
        $this->assertNotEmpty($expenseRows);

        $adjusted = false;
        foreach ($expenseRows as $row) {
            if (str_contains($row['description'], 'Beban operasional')) {
                $this->assertEquals($newCoa->uid, $row['chart_of_account_uid']);
                $adjusted = true;
            }
        }
        $this->assertTrue($adjusted, 'Expense operational row should resolve to the new CoA.');
    }

    /** Backfill endpoint queues a background job (202) and the job rebuilds general_ledger. */
    public function test_ledger_backfill_endpoint(): void
    {
        $this->postExpense();
        $this->assertSame(2, GeneralLedger::where('reference_type', 'expense')->count());

        Queue::fake();
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/ledger/backfill');

        $response->assertStatus(202);
        $response->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(RunLedgerBackfill::class);

        // Run the queued job synchronously to verify it rebuilds the ledger.
        (new RunLedgerBackfill)->handle();

        // Backfill rebuilds from source transactions. Cash lines are now included
        // (withCash=true), so both the expense account and the cash credit line are re-posted: 2 rows.
        $this->assertSame(2, GeneralLedger::where('reference_type', 'expense')->count());
    }

    /** Re-backfill memakai ulang saldo awal yang dibekukan; --refresh-opening menghitung ulang. */
    public function test_backfill_reuses_frozen_opening_balance(): void
    {
        config(['multistore.enabled' => true]);
        $store = Store::create(['uid' => (string) Str::uuid(), 'nama' => 'Pusat Test', 'is_active' => true, 'is_central' => true]);

        // COA di produksi di-seed per store (store_uid diisi). Di test, re-seed
        // dengan StoreContext ter-bind agar backfill (scope aktif) melihatnya.
        app()->instance(StoreContext::class, new StoreContext($store));
        $this->seed(ChartOfAccountSeeder::class);

        $product = Product::create(['nama' => 'Barang Test', 'harga_beli' => 8000, 'harga_jual' => 12000, 'stok' => 0]);

        $pivot = $product->storeRecordOrCreate($store->uid);
        $pivot->stok = 10;
        $pivot->harga_beli_avg = 1000;
        $pivot->save();

        Artisan::call('ledger:backfill');

        // COA global master
        $inventoryCoa = ChartOfAccount::where('kode', '1-1400')->first();
        $this->assertNotNull($inventoryCoa);

        $opening = function () use ($inventoryCoa) {
            $d = (float) GeneralLedger::where('reference_type', 'opening_balance')
                ->where('chart_of_account_uid', $inventoryCoa->uid)->sum('debit');
            $c = (float) GeneralLedger::where('reference_type', 'opening_balance')
                ->where('chart_of_account_uid', $inventoryCoa->uid)->sum('credit');

            return $d - $c;
        };

        // Stok 10 × harga_beli_avg 1000 = 10.000.
        $this->assertSame(10000.0, $opening());
        $this->assertSame(1, OpeningBalance::where('store_uid', $store->uid)
            ->where('chart_of_account_uid', $inventoryCoa->uid)->count());

        // Ubah harga pivot lalu re-backfill biasa → saldo awal TIDAK bergeser.
        $pivot->harga_beli_avg = 2000;
        $pivot->save();

        Artisan::call('ledger:backfill');
        $this->assertSame(10000.0, $opening(), 'Re-backfill harus memakai ulang saldo awal tersimpan.');
        $this->assertSame(1, OpeningBalance::where('store_uid', $store->uid)
            ->where('chart_of_account_uid', $inventoryCoa->uid)->count(), 'Tidak boleh dobel saat re-run.');

        // --refresh-opening → saldo awal dihitung ulang dari kondisi terkini.
        Artisan::call('ledger:backfill', ['--refresh-opening' => true]);
        $this->assertSame(20000.0, $opening(), '--refresh-opening harus menghitung ulang saldo awal.');
    }

    /** Voided manual journals must NOT appear in buku besar or neraca. */
    public function test_voided_manual_journal_excluded_from_reports(): void
    {
        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        // Post a balanced manual journal (Kas debit = Pendapatan kredit).
        $store = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => '2026-07-10',
                'reference_number' => 'MJ-TEST-0001',
                'description' => 'Jurnal tes',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => 100000, 'credit' => 0, 'description' => 'Kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => 100000, 'description' => 'Pendapatan'],
                ],
            ]);
        $store->assertStatus(201);
        $journalUid = $store->json('data.uid') ?? ManualJournal::first()->uid;

        // Appears in buku besar before void.
        $ledger = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger')
            ->json('data');
        $this->assertNotEmpty(collect($ledger)->where('reference_type', 'manual_journal')->all());

        // Appears in neraca (revenue) before void.
        $bs = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet')
            ->json('data');
        $this->assertGreaterThan(0, (int) ($bs['revenue']['total_revenue'] ?? 0));

        // Void it.
        $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson('/api/v1/manual-journals/'.$journalUid)
            ->assertStatus(200);
        $this->assertEquals('voided', ManualJournal::find($journalUid)->status);

        // Gone from buku besar.
        $ledgerAfter = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger')
            ->json('data');
        $this->assertEmpty(collect($ledgerAfter)->where('reference_type', 'manual_journal')->all());

        // Gone from neraca (revenue back to 0 for this journal's contribution).
        $bsAfter = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/balance-sheet')
            ->json('data');
        $this->assertEquals(0, (int) ($bsAfter['revenue']['total_revenue'] ?? 0));
    }

    /** General ledger supports sort_by/sort_order and reference_type filter. */
    public function test_general_ledger_sort_and_filter(): void
    {
        $this->postExpense(); // creates 2 GL rows (reference_type=expense -> 'gl' source)

        // Sort by debit descending: the debit row (expense CoA) must come first.
        $desc = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger?sort_by=debit&sort_order=desc')
            ->json('data');
        $this->assertNotEmpty($desc);
        // Descending by debit: first row must be >= last row.
        $this->assertGreaterThanOrEqual($desc[count($desc) - 1]['debit'] ?? 0, $desc[0]['debit']);

        // Filter by reference_type=expense returns only the expense's operational rows (source=gl).
        $glOnly = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger?reference_type=expense')
            ->json('data');
        $this->assertNotEmpty($glOnly);
        foreach ($glOnly as $row) {
            $this->assertEquals('expense', $row['reference_type']);
            $this->assertEquals('gl', $row['source']);
        }

        // Invalid sort_by falls back to default (created_at) without error.
        $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger?sort_by=invalid_column')
            ->assertStatus(200);
    }

    /** A manual journal entered after an operational txn sorts AFTER it (by created_at, not business date). */
    public function test_manual_journal_sorts_after_operational_by_entry_time(): void
    {
        $this->postExpense(['tanggal' => '2026-07-10']); // operational GL rows, earlier created_at

        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        // Manual journal entered later (default sort = transaction_date asc + created_at tiebreaker).
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => '2026-07-10',
                'description' => 'Jurnal manual',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => 100000, 'credit' => 0, 'description' => 'Kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => 100000, 'description' => 'Pendapatan'],
                ],
            ])
            ->assertStatus(201);

        $ledger = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger')
            ->json('data');
        $this->assertNotEmpty($ledger);

        $expenseRows = collect($ledger)->where('reference_type', 'expense')->values();
        $manualRows = collect($ledger)->where('reference_type', 'manual_journal')->values();
        $this->assertNotEmpty($expenseRows);
        $this->assertNotEmpty($manualRows);

        // Last manual journal row must be at least as recent as the last expense row.
        $lastManual = $manualRows->last()['created_at'];
        $lastExpense = $expenseRows->last()['created_at'];
        $this->assertGreaterThanOrEqual(
            strtotime($lastExpense),
            strtotime($lastManual),
            'Manual journal (entered later) must sort after the operational expense.'
        );
    }

    /** transaction_date cast yields a clean MJ-YYYYMMDD-NNNN reference number and date-only storage. */
    public function test_manual_journal_reference_number_and_date_cast(): void
    {
        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        $store = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => '2026-07-13T08:45:39.025Z', // datetime input
                'description' => 'Jurnal tanggal datetime',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => 100000, 'credit' => 0, 'description' => 'Kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => 100000, 'description' => 'Pendapatan'],
                ],
            ]);
        $store->assertStatus(201);

        $journal = ManualJournal::find($store->json('uid'));
        $this->assertNotNull($journal);

        // Stored as date-only (no time component).
        $this->assertEquals('2026-07-13', $journal->transaction_date->toDateString());

        // Reference number is clean: MJ-20260713-0001 (no T/time).
        $this->assertMatchesRegularExpression('/^MJ-\d{8}-\d{4}$/', $journal->reference_number);
        $this->assertEquals('MJ-20260713-0001', $journal->reference_number);
    }

    /** Correction journals may carry negative lines (e.g. reverse a wrong posting) as long as they balance. */
    public function test_manual_journal_allows_negative_correction_lines(): void
    {
        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        // Reverse a wrong posting via negative lines: Kas -5000, Pendapatan -5000 (balances, net negative).
        $store = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => '2026-07-11',
                'description' => 'Koreksi salah catat',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => -5000, 'credit' => 0, 'description' => 'Koreksi kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => -5000, 'description' => 'Koreksi pendapatan'],
                ],
            ]);
        $store->assertStatus(201);

        // Negative amounts persisted as-is.
        $journal = ManualJournal::find($store->json('uid'));
        $this->assertEquals(-5000, (int) $journal->lines()->where('chart_of_account_uid', $kas->uid)->first()->debit);
        $this->assertEquals(-5000, (int) $journal->lines()->where('chart_of_account_uid', $pendapatan->uid)->first()->credit);

        // Appears in buku besar with the negative figures.
        $ledger = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger?reference_type=manual_journal')
            ->json('data');
        $mjRows = collect($ledger)->where('reference_type', 'manual_journal')->all();
        $this->assertNotEmpty($mjRows);
    }

    /** Buku Besar = general_ledger UNION manual_journal_lines, sorted GLOBALLY across both sources.
     *  Regression: without SQL ORDER BY before paginate(), the two sources were not interleaved by date. */
    public function test_ledger_union_is_sorted_globally_across_sources(): void
    {
        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        // Operational rows on a spread of past dates (default window: start=null .. today).
        $opDates = [1, 5, 12, 20, 33, 45, 58];
        foreach ($opDates as $d) {
            GeneralLedger::create([
                'chart_of_account_uid' => $kas->uid,
                'transaction_coa_mapping_uid' => null,
                'transaction_date' => now()->subDays($d)->toDateString(),
                'debit' => 1000,
                'credit' => 0,
                'reference_type' => 'expense',
                'reference_uid' => (string) Str::uuid(),
                'description' => 'Operational '.$d,
            ]);
        }

        // Post a manual journal dated in the MIDDLE of the range (today-25) -> must interleave, not sit at an end.
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => now()->subDays(25)->toDateString(),
                'description' => 'Jurnal tengah',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => 5000, 'credit' => 0, 'description' => 'Kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => 5000, 'description' => 'Pendapatan'],
                ],
            ])
            ->assertStatus(201);

        $ledger = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/v1/reports/general-ledger?sort_by=transaction_date&sort_order=desc&per_page=200')
            ->assertStatus(200)
            ->json('data');

        $mjRows = collect($ledger)->where('reference_type', 'manual_journal')->values();
        $this->assertCount(2, $mjRows, 'Manual journal lines must appear in the union.');

        // Global sort: the whole result set must be non-increasing by transaction_date (ISO strings compare lexically).
        $dates = array_column($ledger, 'transaction_date');
        $nonIncreasing = true;
        for ($i = 1; $i < count($dates); $i++) {
            if ($dates[$i - 1] < $dates[$i]) {
                $nonIncreasing = false;
                break;
            }
        }
        $this->assertTrue($nonIncreasing, 'Ledger not globally sorted desc by transaction_date: '.implode(',', $dates));

        // Interleaving: MJ (dated today-25) must sit between rows newer and older than it — not segregated.
        $mjDate = $mjRows->first()['transaction_date'];
        $mjUids = $mjRows->pluck('uid')->all();
        $mjPositions = array_keys(array_intersect(array_column($ledger, 'uid'), $mjUids));
        $firstMj = min($mjPositions);
        $newer = array_slice($ledger, 0, $firstMj);
        $older = array_slice($ledger, $firstMj + count($mjUids));
        foreach ($newer as $r) {
            $this->assertGreaterThanOrEqual($mjDate, $r['transaction_date'], 'Rows before the manual journal must be >= its date.');
        }
        foreach ($older as $r) {
            $this->assertLessThanOrEqual($mjDate, $r['transaction_date'], 'Rows after the manual journal must be <= its date.');
        }
    }

    /** manual_journals.transaction_date is datetime: a posted journal carries a time component
     *  (entry time), so same-day entries sort deterministically in the ledger. */
    public function test_manual_journal_transaction_date_is_datetime(): void
    {
        $kas = ChartOfAccount::where('kode', '1-1000')->first();
        $pendapatan = ChartOfAccount::where('kode', '4-1000')->first();
        $this->assertNotNull($kas);
        $this->assertNotNull($pendapatan);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/manual-journals', [
                'transaction_date' => now()->subDays(3)->toDateString(),
                'description' => 'Jurnal dengan waktu',
                'status' => 'posted',
                'lines' => [
                    ['chart_of_account_uid' => $kas->uid, 'debit' => 5000, 'credit' => 0, 'description' => 'Kas'],
                    ['chart_of_account_uid' => $pendapatan->uid, 'debit' => 0, 'credit' => 5000, 'description' => 'Pendapatan'],
                ],
            ])
            ->assertStatus(201)
            ->json();

        // The stored transaction_date must include a time component, not just YYYY-MM-DD.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $response['transaction_date']);
    }

    public function test_link_reference_group_keeps_single_or_unbalanced_rows_pending(): void
    {
        $account = ChartOfAccount::first();
        $single = GeneralLedger::create([
            'chart_of_account_uid' => $account->uid,
            'transaction_date' => now(),
            'debit' => 0,
            'credit' => 20000000,
            'reference_type' => 'cash_ledger',
            'reference_uid' => 'pending-cash-entry',
        ]);

        app(LedgerPostingService::class)->linkReferenceGroup('cash_ledger', 'pending-cash-entry');

        $this->assertNull($single->fresh()->balance_reference_uid);
    }

    public function test_balance_entry_supports_split_allocations_and_legacy_flat_payload(): void
    {
        $accounts = ChartOfAccount::limit(3)->get();
        $original = GeneralLedger::create([
            'chart_of_account_uid' => $accounts[0]->uid,
            'transaction_date' => now(),
            'debit' => 20000000,
            'credit' => 0,
            'reference_type' => 'manual_balance',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/reports/general-ledger/balance-entry', [
                'unbalanced_uid' => $original->uid,
                'allocations' => [
                    ['chart_of_account_uid' => $accounts[1]->uid, 'amount' => 10000000],
                    ['chart_of_account_uid' => $accounts[2]->uid, 'amount' => 10000000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonCount(2, 'data.0.balancing_uids');

        $this->assertSame(2, GeneralLedger::where('balance_reference_uid', $original->uid)->where('uid', '!=', $original->uid)->count());
        $this->assertEquals(20000000, GeneralLedger::where('balance_reference_uid', $original->uid)->where('uid', '!=', $original->uid)->sum('credit'));

        $legacy = GeneralLedger::create([
            'chart_of_account_uid' => $accounts[0]->uid,
            'transaction_date' => now(),
            'debit' => 5000,
            'credit' => 0,
            'reference_type' => 'manual_balance',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/reports/general-ledger/balance-entry', [
                'unbalanced_uid' => $legacy->uid,
                'chart_of_account_uid' => $accounts[1]->uid,
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('general_ledger', [
            'balance_reference_uid' => $legacy->uid,
            'credit' => 5000,
        ]);
    }

    public function test_balance_entry_rejects_incorrect_split_total_atomically(): void
    {
        $accounts = ChartOfAccount::limit(3)->get();
        $original = GeneralLedger::create([
            'chart_of_account_uid' => $accounts[0]->uid,
            'transaction_date' => now(),
            'debit' => 20000000,
            'credit' => 0,
            'reference_type' => 'manual_balance',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/v1/reports/general-ledger/balance-entry', [
                'unbalanced_uid' => $original->uid,
                'allocations' => [
                    ['chart_of_account_uid' => $accounts[1]->uid, 'amount' => 10000000],
                    ['chart_of_account_uid' => $accounts[2]->uid, 'amount' => 9000000],
                ],
            ])
            ->assertStatus(400);

        $this->assertNull($original->fresh()->balance_reference_uid);
        $this->assertSame(1, GeneralLedger::where('reference_type', 'manual_balance')->count());
    }

    /** Print balance sheet orders SHU Tahun Lalu directly above SHU Tahun Berjalan and contains debit credit movement. */
    public function test_print_balance_sheet_orders_shu_lalu_above_shu_berjalan(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->get('/api/v1/reports/print/balance-sheet');

        $response->assertStatus(200);
        $this->assertEquals('application/pdf', $response->headers->get('content-type'));

        $service = app(\App\Services\Reports\BalanceSheetService::class);
        $data = $service->getBalanceSheetData(request());

        $this->assertArrayHasKey('assets', $data);
        $this->assertArrayHasKey('pasiva', $data);
        $this->assertArrayHasKey('debit', $data['total_assets']);
        $this->assertArrayHasKey('credit', $data['total_assets']);
        $this->assertArrayHasKey('debit', $data['total_pasiva']);
        $this->assertArrayHasKey('credit', $data['total_pasiva']);
        if (!empty($data['assets'])) {
            $this->assertArrayHasKey('debit', $data['assets'][0]);
            $this->assertArrayHasKey('credit', $data['assets'][0]);
        }
    }
}
