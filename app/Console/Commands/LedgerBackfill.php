<?php

namespace App\Console\Commands;

use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\GeneralLedger;
use App\Models\Member;
use App\Models\MemberPayment;
use App\Models\OpeningBalance;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnSettlement;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\StockTransferItem;
use App\Models\Store;
use App\Models\SupplierPayment;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LedgerBackfill extends Command
{
    protected $signature = 'ledger:backfill {--refresh-opening : Hitung ulang saldo awal dari kondisi terkini} {--dry-run : Simulate backfill inside a rolled-back transaction without modifying data}';

    protected $description = 'Backfill general_ledger from historical operational transactions';

    public function handle(LedgerPostingService $ledger): int
    {
        $isDryRun = (bool) $this->option('dry-run');

        if ($isDryRun) {
            $this->warn('DRY RUN MODE ENABLED — no changes will be committed to the database.');
            DB::beginTransaction();
        }

        try {
            // ponytail: enable multistore scope so COA/mapping lookups resolve per-store.
            // Save/restore original config so tests and caller state are not contaminated.
            $origMultistore = config('multistore.enabled', false);
            config(['multistore.enabled' => true]);

            // ponytail: preload all stores; bind StoreContext per-source-model so
            // COA/mapping resolution uses the correct store scope, but model queries
            // still return all rows (including null store_uid legacy/test data).
            $stores = Store::all()->keyBy('uid');

            $this->info('Clearing existing general_ledger...');
            // ponytail: DELETE can hang indefinitely if another session holds a row lock.
            // TRUNCATE acquires ACCESS EXCLUSIVE lock — if another transaction holds even
            // a ROW EXCLUSIVE lock on this table, the TRUNCATE will error after 5s instead
            // of hanging forever. This surfaces the real problem (stale lock) vs silent hang.
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET lock_timeout = '5s'");
            }
            if ($isDryRun) {
                DB::table('general_ledger')->delete();
            } else {
                DB::table('general_ledger')->truncate();
            }

        $this->info('Backfilling sales (cash and non-cash)...');
        // ponytail: fetch ALL stores. The BelongsToStore global scope keys on the bound
        // StoreContext, and scopeToStore() below binds it per row — so without removing the
        // scope here, every chunk after the first would only fetch the last-bound store.
        Sale::withoutGlobalScope('store')->with(['items' => fn ($q) => $q->withoutGlobalScope('store')])
            ->chunkById(500, function ($rows) use ($ledger, $stores) {
                $lines = [];
                foreach ($rows as $sale) {
                    $this->scopeToStore($sale->store_uid, $stores);
                    $lines = array_merge($lines, $ledger->saleLines($sale, true));
                }
                $ledger->insertLines($lines);
                foreach ($rows as $sale) {
                    $this->scopeToStore($sale->store_uid, $stores);
                    $ledger->linkReferenceGroup('sale', $sale->uid);
                }
            });

        $this->info('Backfilling stock receivings...');
        StockReceiving::withoutGlobalScope('store')->chunkById(500, function ($rows) use ($ledger, $stores) {
            $lines = [];
            foreach ($rows as $receiving) {
                $this->scopeToStore($receiving->store_uid, $stores);
                $lines = array_merge($lines, $ledger->stockReceivingLines($receiving));
            }
            $ledger->insertLines($lines);
            foreach ($rows as $receiving) {
                $this->scopeToStore($receiving->store_uid, $stores);
                $ledger->linkReferenceGroup('stock_receiving', $receiving->uid);
            }
        });

        $this->info('Backfilling supplier payments (cash and non-cash)...');
        SupplierPayment::withoutGlobalScope('store')->chunkById(500, function ($rows) use ($ledger, $stores) {
            $lines = [];
            foreach ($rows as $payment) {
                $this->scopeToStore($payment->store_uid, $stores);
                $lines = array_merge($lines, $ledger->supplierPaymentLines($payment, true));
            }
            $ledger->insertLines($lines);
            foreach ($rows as $payment) {
                $this->scopeToStore($payment->store_uid, $stores);
                $ledger->linkReferenceGroup('supplier_payment', $payment->uid);
            }
        });

        $this->info('Backfilling expenses (cash and non-cash)...');
        Expense::withoutGlobalScope('store')->chunkById(500, function ($rows) use ($ledger, $stores) {
            $lines = [];
            foreach ($rows as $expense) {
                $this->scopeToStore($expense->store_uid, $stores);
                $lines = array_merge($lines, $ledger->expenseLines($expense, true));
            }
            $ledger->insertLines($lines);
            foreach ($rows as $expense) {
                $this->scopeToStore($expense->store_uid, $stores);
                $ledger->linkReferenceGroup('expense', $expense->uid);
            }
        });

        $this->info('Backfilling member payments (AR and cash)...');
        MemberPayment::withoutGlobalScope('store')->where('status', '!=', 'void')->chunkById(500, function ($rows) use ($ledger, $stores) {
            $lines = [];
            foreach ($rows as $payment) {
                $this->scopeToStore($payment->store_uid, $stores);
                $lines = array_merge($lines, $ledger->memberPaymentLines($payment, true));
            }
            $ledger->insertLines($lines);
            foreach ($rows as $payment) {
                $this->scopeToStore($payment->store_uid, $stores);
                $ledger->linkReferenceGroup('member_payment', $payment->uid);
            }
        });

        $this->info('Backfilling purchase returns (AP/inventory/cash)...');
        PurchaseReturn::withoutGlobalScope('store')
            ->with(['settlements' => fn ($q) => $q->withoutGlobalScope('store')])
            ->where('status', 'completed')->chunkById(500, function ($rows) use ($ledger, $stores) {
                $lines = [];
                foreach ($rows as $return) {
                    $this->scopeToStore($return->store_uid, $stores);
                    $lines = array_merge($lines, $ledger->purchaseReturnLines($return, true));
                }
                $ledger->insertLines($lines);
                foreach ($rows as $return) {
                    $this->scopeToStore($return->store_uid, $stores);
                    $ledger->linkReferenceGroup('purchase_return', $return->uid);
                }
            });

        // ponytail: stock movements (adjustment/opname/in-transit transfer + transfer_loss)
        // must post BEFORE opening balances, which derive from GL net.
        $this->backfillStockMovements($ledger);

        // ponytail: backfill CashLedger void reversal entries only. The regular
        // cash side is handled by *Lines() methods with $withCash=true above.
        // Void CashLedger rows (sale_void, supplier_payment_void, etc.) produce
        // reversal GL entries that balance out the original transaction rows.
        $voidCategories = ['sale_void', 'supplier_payment_void', 'expense_void', 'debt_payment_void'];
        $this->info('Backfilling void reversal lines (CashLedger)...');
        CashLedger::withoutGlobalScope('store')->whereIn('kategori', $voidCategories)
            ->with([
                'sale' => fn ($q) => $q->withoutGlobalScope('store'),
                'supplierPayment' => fn ($q) => $q->withoutGlobalScope('store'),
                'expense' => fn ($q) => $q->withoutGlobalScope('store'),
                'memberPayment' => fn ($q) => $q->withoutGlobalScope('store'),
            ])
            ->chunkById(500, function ($rows) use ($ledger, $stores) {
                $lines = [];
                foreach ($rows as $cash) {
                    $this->scopeToStore($cash->store_uid, $stores);
                    $lines = array_merge($lines, $ledger->cashLedgerLines($cash));
                }
                $ledger->insertLines($lines);
            });

        // Opening balances: computed per-store so each store gets its own.
        // Saldo awal dihitung SEKALI dari kondisi terkini (operationalSnapshots), lalu
        // dibekukan di tabel opening_balances. Re-backfill biasa hanya repost transaksi
        // operasional + memakai ulang saldo awal tersimpan — perubahan harga pivot tidak
        // lagi menggeser neraca. --refresh-opening untuk sengaja menghitung ulang.
        // ponytail: CashLedger is NOT backfilled — its entries are single-sided operational
        // records (debit_manual, cash_out etc) with no opposite accounting entry. The opening
        // balance formula (operational - GL net) already captures the net cash effect of all
        // non-backfilled CashLedger movements.
        $refreshOpening = (bool) $this->option('refresh-opening');
        if ($refreshOpening) {
            $this->info('Refresh opening balances dari kondisi terkini...');
            OpeningBalance::query()->truncate();
        }

        $totalLinked = 0;
        foreach ($stores as $store) {
            app()->instance(StoreContext::class, new StoreContext($store));
            $this->info("  Opening balances: {$store->nama} ({$store->uid})");

            $minDate = GeneralLedger::min('transaction_date');
            $openingDate = $minDate
                ? Carbon::parse($minDate)->subDay()->toDateString()
                : now()->subDay()->toDateString();

            $stored = OpeningBalance::where('store_uid', $store->uid)->get();

            if ($stored->isEmpty()) {
                // Backfill pertama untuk store ini: hitung saldo awal dari kondisi terkini.
                $openingLines = $this->computeOpeningLines($openingDate);
                foreach ($openingLines as $line) {
                    OpeningBalance::updateOrCreate(
                        [
                            'store_uid' => $store->uid,
                            'chart_of_account_uid' => $line['chart_of_account_uid'],
                        ],
                        ['debit' => (int) round($line['debit']), 'credit' => (int) round($line['credit'])]
                    );
                }
            } else {
                // Re-backfill: pakai ulang saldo awal yang sudah dibekukan.
                $openingLines = $stored->map(fn ($row) => [
                    'chart_of_account_uid' => $row->chart_of_account_uid,
                    'transaction_date' => $openingDate,
                    'debit' => (float) $row->debit,
                    'credit' => (float) $row->credit,
                    'reference_type' => 'opening_balance',
                    'reference_uid' => null,
                    'description' => 'Saldo awal',
                ])->all();
            }

            $ledger->insertLines($openingLines);

            // ponytail: most groups already linked per-chunk above. This pass catches only
            // opening_balance (reference_uid=NULL) and cash_ledger void rows.
            $storeLinked = $ledger->linkPending();
            $totalLinked += $storeLinked;
            $this->info("    Opening: {$openingDate}, lines: ".count($openingLines).", linked: {$storeLinked}");
        }

        $this->info("Done. {$totalLinked} total linked.");

        $this->info('Prefixing GL descriptions with source identifiers...');

        $descMappings = [
            ['ref' => 'sale',              'table' => 'sales',               'col' => 'nomor_transaksi'],
            ['ref' => 'stock_receiving',    'table' => 'stock_receivings',    'col' => 'nomor_faktur',   'fallback' => 'nomor_penerimaan'],
            ['ref' => 'supplier_payment',   'table' => 'supplier_payments',   'col' => 'nomor_pembayaran'],
            ['ref' => 'expense',            'table' => 'expenses',            'col' => 'nomor_pengeluaran'],
            ['ref' => 'member_payment',     'table' => 'member_payments',     'col' => 'nomor_pembayaran'],
            ['ref' => 'purchase_return',    'table' => 'purchase_returns',    'col' => 'nomor_retur'],
        ];

        // ponytail: single JOIN-based UPDATE per mapping type instead of N+1 per-row updates.
        // using sqlite-compatible updates for tests, falling back to fast postgres logic where possible
        foreach ($descMappings as $m) {
            $colExpr = isset($m['fallback'])
                ? "COALESCE(NULLIF(s.{$m['col']}, ''), s.{$m['fallback']})"
                : "s.{$m['col']}";
            $whereExpr = isset($m['fallback'])
                ? "(s.{$m['col']} IS NOT NULL AND s.{$m['col']} != '' OR s.{$m['fallback']} IS NOT NULL AND s.{$m['fallback']} != '')"
                : "s.{$m['col']} IS NOT NULL";

            if (DB::getDriverName() === 'sqlite') {
                $updated = DB::update("
                    UPDATE general_ledger
                    SET description = (
                        SELECT {$colExpr} || ' — ' || general_ledger.description
                        FROM {$m['table']} s
                        WHERE s.uid = general_ledger.reference_uid
                    )
                    WHERE reference_type = ?
                      AND description NOT LIKE '% — %'
                      AND EXISTS (
                          SELECT 1
                          FROM {$m['table']} s
                          WHERE s.uid = general_ledger.reference_uid
                            AND {$whereExpr}
                      )
                ", [$m['ref']]);
            } else {
                $updated = DB::update("
                    UPDATE general_ledger g
                    SET description = {$colExpr} || ' — ' || g.description
                    FROM {$m['table']} s
                    WHERE g.reference_type = ?
                      AND g.reference_uid = s.uid
                      AND {$whereExpr}
                      AND g.description NOT LIKE '% — %'
                ", [$m['ref']]);
            }

            $this->info("  {$m['ref']}: {$updated} rows");
        }

        // ponytail: backfill void GL descriptions — cash_ledger rows are a 2-hop join:
        // general_ledger → cash_ledger → source transaction table.
        $voidMappings = [
            ['kategori' => 'sale_void',             'sourceTable' => 'sales',                'sourceCol' => 'nomor_transaksi',   'cashCol' => 'sale_uid'],
            ['kategori' => 'supplier_payment_void',  'sourceTable' => 'supplier_payments',    'sourceCol' => 'nomor_pembayaran',   'cashCol' => 'supplier_payment_uid'],
            ['kategori' => 'expense_void',           'sourceTable' => 'expenses',             'sourceCol' => 'nomor_pengeluaran',  'cashCol' => 'expense_uid'],
            ['kategori' => 'debt_payment_void',      'sourceTable' => 'member_payments',      'sourceCol' => 'nomor_pembayaran',   'cashCol' => 'member_payment_uid'],
        ];

        foreach ($voidMappings as $m) {
            if (DB::getDriverName() === 'sqlite') {
                $updated = DB::update("
                    UPDATE general_ledger
                    SET description = (
                        SELECT s.{$m['sourceCol']} || ' — ' || general_ledger.description
                        FROM cash_ledger c
                        JOIN {$m['sourceTable']} s ON c.{$m['cashCol']} = s.uid
                        WHERE c.uid = general_ledger.reference_uid
                    )
                    WHERE reference_type = 'cash_ledger'
                      AND description NOT LIKE '% — %'
                      AND EXISTS (
                          SELECT 1
                          FROM cash_ledger c
                          JOIN {$m['sourceTable']} s ON c.{$m['cashCol']} = s.uid
                          WHERE c.uid = general_ledger.reference_uid
                            AND c.kategori = ?
                            AND s.{$m['sourceCol']} IS NOT NULL
                      )
                ", [$m['kategori']]);
            } else {
                $updated = DB::update("
                    UPDATE general_ledger g
                    SET description = s.{$m['sourceCol']} || ' — ' || g.description
                    FROM cash_ledger c
                    JOIN {$m['sourceTable']} s ON c.{$m['cashCol']} = s.uid
                    WHERE g.reference_type = 'cash_ledger'
                      AND g.reference_uid = c.uid
                      AND c.kategori = ?
                      AND s.{$m['sourceCol']} IS NOT NULL
                      AND g.description NOT LIKE '% — %'
                ", [$m['kategori']]);
            }

            $this->info("  cash_ledger {$m['kategori']}: {$updated} rows");
        }

        // ponytail: restore original state so tests and callers are not contaminated
        config(['multistore.enabled' => $origMultistore]);
        app()->forgetInstance(StoreContext::class);

        if ($isDryRun) {
            $totalGlRows = DB::table('general_ledger')->count();
            $this->warn("DRY RUN: Completed simulation with {$totalGlRows} GL entries generated.");
            DB::rollBack();
            $this->info('Database rolled back successfully. No permanent changes made.');
        }

        return self::SUCCESS;
    } catch (\Throwable $e) {
        if ($isDryRun) {
            DB::rollBack();
        }
        $this->error('Backfill failed: ' . $e->getMessage());
        throw $e;
    }
    }

    // ponytail: backfill GL for stock movements (adjustment/opname + in-transit transfer
    // and transfer_loss). Shared with the standalone stock-transfer:backfill-gl command.
    // Pass 1 creates missing transfer_loss movements for historical validated shortfalls;
    // Pass 2 (re)posts GL for every stock movement with the correct store scope.
    public function backfillStockMovements(LedgerPostingService $ledger): void
    {
        $origMultistore = config('multistore.enabled', false);
        config(['multistore.enabled' => true]);
        $stores = Store::all()->keyBy('uid');

        $created = 0;
        StockTransferItem::withoutGlobalScope('store')->whereNotNull('validated_at')
            ->whereColumn('kuantitas_diterima', '<', 'kuantitas')
            ->chunkById(500, function ($items) use (&$created) {
                foreach ($items as $item) {
                    $loss = (float) $item->kuantitas - (float) $item->kuantitas_diterima - (float) ($item->kuantitas_return ?? 0);
                    if ($loss <= 0) {
                        continue;
                    }
                    $transfer = $item->transfer;
                    if (! $transfer) {
                        continue;
                    }
                    $exists = StockMovement::withoutGlobalScope('store')->where('referensi_uid', $transfer->uid)
                        ->where('product_uid', $item->product_uid)
                        ->where('tipe', 'transfer_loss')
                        ->exists();
                    if ($exists) {
                        continue;
                    }

                    StockMovement::withoutEvents(fn () => StockMovement::create([
                        'store_uid' => $transfer->store_uid_source,
                        'product_uid' => $item->product_uid,
                        'tipe' => 'transfer_loss',
                        'kuantitas' => -$loss,
                        'stok_sebelum' => $item->stok_sebelum_source ?: 0,
                        'stok_sesudah' => $item->stok_sebelum_source ?: 0,
                        'referensi_uid' => $transfer->uid,
                        'referensi_tipe' => 'stock_transfer',
                        'alasan' => "Loss selisih mutasi {$transfer->nomor_transfer}",
                        'user_uid' => null,
                    ]));
                    $created++;
                }
            });
        $this->info("Created {$created} missing transfer_loss movements.");

        $posted = 0;
        StockMovement::withoutGlobalScope('store')->whereIn('tipe', ['adjustment', 'opname', 'transfer_out', 'transfer_in', 'transfer_loss'])
            ->with('product')
            ->chunkById(500, function ($rows) use ($ledger, $stores, &$posted) {
                foreach ($rows as $movement) {
                    $this->scopeToStore($movement->store_uid, $stores);
                    $ledger->post($movement);
                    $posted++;
                }
            });
        $this->info("Posted GL for {$posted} stock movements.");

        config(['multistore.enabled' => $origMultistore]);
        app()->forgetInstance(StoreContext::class);
    }

    // ponytail: bind StoreContext to the given store for COA/mapping lookups during
    // line generation. Falls back to unbinding if store_uid is null (legacy/test data
    // without a store assignment will use 'global' resolution).
    private function scopeToStore(?string $storeUid, $stores): void
    {
        if ($storeUid && isset($stores[$storeUid])) {
            app()->instance(StoreContext::class, new StoreContext($stores[$storeUid]));
        } else {
            app()->forgetInstance(StoreContext::class);
        }
    }

    /**
     * Hitung baris opening balance per store dari kondisi terkini:
     * opening = operational snapshot − GL net (agar saldo hari ini = opening + GL).
     * Termasuk Modal (3-1000) = A − L − profit, plus penyesuaian selisih pembulatan.
     */
    private function computeOpeningLines(string $openingDate): array
    {
        $op = $this->operationalSnapshots();
        $glNet = GeneralLedger::select('chart_of_account_uid', DB::raw('SUM(debit) as d'), DB::raw('SUM(credit) as c'))
            ->groupBy('chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        $coas = ChartOfAccount::all()->keyBy('uid');
        $openingLines = [];
        $assetsOp = 0;
        $liabilitiesOp = 0;

        foreach ($coas as $coa) {
            if (! array_key_exists($coa->kode, $op)) {
                continue;
            }
            $operational = (float) $op[$coa->kode];
            $g = $glNet[$coa->uid] ?? null;
            $glNetAmt = $g
                ? ($coa->saldo_normal === 'debit' ? ((float) $g->d - (float) $g->c) : ((float) $g->c - (float) $g->d))
                : 0.0;
            $opening = $operational - $glNetAmt;

            if ($coa->tipe === 'asset') {
                $assetsOp += $operational;
            } elseif ($coa->tipe === 'liability') {
                $liabilitiesOp += $operational;
            }

            if (abs($opening) < 0.01) {
                continue;
            }

            if ($coa->saldo_normal === 'debit') {
                $debit = $opening > 0 ? $opening : 0;
                $credit = $opening < 0 ? -$opening : 0;
            } else {
                $credit = $opening > 0 ? $opening : 0;
                $debit = $opening < 0 ? -$opening : 0;
            }

            $openingLines[] = [
                'chart_of_account_uid' => $coa->uid,
                'transaction_date' => $openingDate,
                'debit' => $debit,
                'credit' => $credit,
                'reference_type' => 'opening_balance',
                'reference_uid' => null,
                'description' => 'Saldo awal',
            ];
        }

        // Modal = A - L - profit (the beginning capital the old sheet omitted).
        $profit = $this->computeProfit();
        $modal = $assetsOp - $liabilitiesOp - $profit;
        if (abs($modal) >= 0.01) {
            $modalCoa = ChartOfAccount::where('kode', '3-1000')->firstOrFail();
            $openingLines[] = [
                'chart_of_account_uid' => $modalCoa->uid,
                'transaction_date' => $openingDate,
                'debit' => $modal < 0 ? -$modal : 0,
                'credit' => $modal > 0 ? $modal : 0,
                'reference_type' => 'opening_balance',
                'reference_uid' => null,
                'description' => 'Modal',
            ];
        }

        // ponytail: operational snapshots come from different source tables, causing a tiny
        // formula discrepancy (~0.001%). Adjust modal so opening_balance debits == credits.
        $totalDebit = array_sum(array_column($openingLines, 'debit'));
        $totalCredit = array_sum(array_column($openingLines, 'credit'));
        $diff = round($totalDebit - $totalCredit, 2);
        if (abs($diff) >= 0.01) {
            $lastIdx = count($openingLines) - 1;
            if ($diff > 0) {
                $openingLines[$lastIdx]['credit'] = round($openingLines[$lastIdx]['credit'] + $diff, 2);
            } else {
                $openingLines[$lastIdx]['debit'] = round($openingLines[$lastIdx]['debit'] + abs($diff), 2);
            }
        }

        return $openingLines;
    }

    // ponytail: mirror the original BalanceSheetService operational formulas exactly
    private function operationalSnapshots(): array
    {
        $kas = (int) CashAccount::query()->whereIn('tipe', ['cash', 'register'])->sum('saldo');
        $bank = (int) CashAccount::query()->where('tipe', 'bank')->sum('saldo');
        $piutang = (int) Member::query()->sum('hutang');
        // ponytail: multistore stock lives per store in product_stores; products.stok stays 0
        // once multistore is enabled, which zeroed the inventory snapshot (and then the opening
        // balance) on prod. Fall back to products.stok only when no per-store rows exist (legacy).
        $inventory = (int) ProductStore::query()
            ->selectRaw('COALESCE(SUM(stok * harga_beli_avg), 0) as total')
            ->value('total');
        if ($inventory === 0 && ProductStore::query()->count() === 0) {
            $inventory = (int) Product::query()
                ->selectRaw('COALESCE(SUM(stok * harga_beli_avg), 0) as total')
                ->value('total');
        }
        // AP via aggregates (mirrors getSisaHutangAttribute, avoids N+1 over 1600+ receivings)
        $receivings = StockReceiving::query()->pluck('nilai_faktur', 'uid');
        $paid = SupplierPayment::where('status', '!=', 'void')
            ->groupBy('stock_receiving_uid')
            ->select('stock_receiving_uid', DB::raw('SUM(jumlah_bayar) as t'))
            ->pluck('t', 'stock_receiving_uid');
        $returns = PurchaseReturn::where('status', 'completed')
            ->groupBy('stock_receiving_uid')
            ->select('stock_receiving_uid', DB::raw('SUM(total_nominal) as t'))
            ->pluck('t', 'stock_receiving_uid');
        $refunds = PurchaseReturnSettlement::query()
            ->join('purchase_returns', 'purchase_returns.uid', '=', 'purchase_return_settlements.purchase_return_uid')
            ->where('purchase_return_settlements.status', '!=', 'void')
            ->where('purchase_return_settlements.resolution_type', 'refund')
            ->where('purchase_returns.status', 'completed')
            ->groupBy('purchase_returns.stock_receiving_uid')
            ->select('purchase_returns.stock_receiving_uid', DB::raw('SUM(purchase_return_settlements.amount) as t'))
            ->pluck('t', 'stock_receiving_uid');
        $hutang = 0;
        foreach ($receivings as $uid => $nf) {
            $sisa = max(0, (float) $nf - (float) ($returns[$uid] ?? 0) - (float) ($paid[$uid] ?? 0) + (float) ($refunds[$uid] ?? 0));
            $hutang += $sisa;
        }
        $hutang = (int) $hutang;

        return [
            '1-1000' => $kas,
            '1-1100' => $bank,
            '1-1200' => $piutang,
            '1-1300' => $inventory,
            '2-1000' => $hutang,
        ];
    }

    // ponytail: mirror BalanceSheetService profit (all revenue CoAs - all expense CoAs)
    private function computeProfit(): float
    {
        $rows = GeneralLedger::select('chart_of_account_uid', DB::raw('SUM(debit) as d'), DB::raw('SUM(credit) as c'))
            ->groupBy('chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        $profit = 0.0;
        foreach (ChartOfAccount::all() as $coa) {
            $g = $rows[$coa->uid] ?? null;
            if (! $g) {
                continue;
            }
            $d = (float) $g->d;
            $c = (float) $g->c;
            if ($coa->tipe === 'revenue') {
                $profit += $c - $d;
            } elseif ($coa->tipe === 'expense') {
                $profit -= $d - $c;
            }
        }

        return $profit;
    }
}
