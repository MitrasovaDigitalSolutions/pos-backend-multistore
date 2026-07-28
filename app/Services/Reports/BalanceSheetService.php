<?php

namespace App\Services\Reports;

use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\GeneralLedger;
use App\Models\ManualJournalLine;
use App\Models\SaleItem;
use App\Models\TransactionCoaMapping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BalanceSheetService
{
    public function getBalanceSheetData(Request $request): array
    {
        $asOfDate = $request->filled('as_of_date')
            ? $request->date('as_of_date')->toDateString()
            : now()->toDateString();
        $previousMonthEnd = \Carbon\Carbon::parse($asOfDate)->subMonthNoOverflow()->endOfMonth()->toDateString();

        $curr = $this->computeBalances($asOfDate);
        $prev = $this->computeBalances($previousMonthEnd);

        // ponytail: fiscal-year boundary for SHU split — prior years end at Dec 31 of previous year
        $currLastYearEnd = \Carbon\Carbon::parse($asOfDate)->startOfYear()->subDay()->toDateString();
        $currPrior = $this->computeBalances($currLastYearEnd);

        $prevLastYearEnd = \Carbon\Carbon::parse($previousMonthEnd)->startOfYear()->subDay()->toDateString();
        $prevPrior = $this->computeBalances($prevLastYearEnd);

        $currFyStart = \Carbon\Carbon::parse($asOfDate)->startOfYear()->toDateString();
        $prevFyStart = \Carbon\Carbon::parse($previousMonthEnd)->startOfYear()->toDateString();
        $currDetail = $this->categoryBreakdown($asOfDate, $currFyStart);
        $prevDetail = $this->categoryBreakdown($previousMonthEnd, $prevFyStart);

        $currShu = $curr['total_revenue'] - $curr['total_expense'];
        $prevShu = $prev['total_revenue'] - $prev['total_expense'];

        // ponytail: split SHU into prior-years and current-fiscal-year
        $currShuLalu = $currPrior['total_revenue'] - $currPrior['total_expense'];
        $currShuBerjalan = $currShu - $currShuLalu;

        $prevShuLalu = $prevPrior['total_revenue'] - $prevPrior['total_expense'];
        $prevShuBerjalan = $prevShu - $prevShuLalu;

        $priorYear = \Carbon\Carbon::parse($asOfDate)->subYear()->year;

        $assets = [];
        $allAssetCoas = array_unique(array_merge(array_column($prev['assets'], 'kode'), array_column($curr['assets'], 'kode')));
        $prevAssetsByKode = array_column($prev['assets'], null, 'kode');
        $currAssetsByKode = array_column($curr['assets'], null, 'kode');

        foreach ($allAssetCoas as $kode) {
            $p = $prevAssetsByKode[$kode] ?? ['nama' => $currAssetsByKode[$kode]['nama'], 'amount' => 0];
            $c = $currAssetsByKode[$kode] ?? ['nama' => $prevAssetsByKode[$kode]['nama'], 'amount' => 0];
            
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $assets[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'curr' => (int) round($c['amount']),
                ];
            }
        }
        
        // sort by kode
        usort($assets, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $pasiva = [];
        
        // 1. Liabilities
        $allLiabCoas = array_unique(array_merge(array_column($prev['liabilities'], 'kode'), array_column($curr['liabilities'], 'kode')));
        $prevLiabByKode = array_column($prev['liabilities'], null, 'kode');
        $currLiabByKode = array_column($curr['liabilities'], null, 'kode');
        $liabilitiesItems = [];
        foreach ($allLiabCoas as $kode) {
            $p = $prevLiabByKode[$kode] ?? ['nama' => $currLiabByKode[$kode]['nama'], 'amount' => 0];
            $c = $currLiabByKode[$kode] ?? ['nama' => $prevLiabByKode[$kode]['nama'], 'amount' => 0];
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $liabilitiesItems[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'curr' => (int) round($c['amount']),
                ];
            }
        }
        usort($liabilitiesItems, fn($a, $b) => strcmp($a['kode'], $b['kode']));
        foreach ($liabilitiesItems as $item) $pasiva[] = $item;

        // 2. Equity
        $allEquityCoas = array_unique(array_merge(array_column($prev['equity'], 'kode'), array_column($curr['equity'], 'kode')));
        $prevEqByKode = array_column($prev['equity'], null, 'kode');
        $currEqByKode = array_column($curr['equity'], null, 'kode');
        $equityItems = [];
        foreach ($allEquityCoas as $kode) {
            $p = $prevEqByKode[$kode] ?? ['nama' => $currEqByKode[$kode]['nama'], 'amount' => 0];
            $c = $currEqByKode[$kode] ?? ['nama' => $prevEqByKode[$kode]['nama'], 'amount' => 0];
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $equityItems[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'curr' => (int) round($c['amount']),
                    'is_shu_lalu' => $kode === '3-1200',
                ];
            }
        }
        usort($equityItems, fn($a, $b) => strcmp($a['kode'], $b['kode']));
        foreach ($equityItems as $item) $pasiva[] = $item;

        // 3. SHU Tahun Lalu (accumulated from prior fiscal years)
        $pasiva[] = [
            'kode' => '',
            'nama' => "SHU Tahun Lalu (Tahun {$priorYear} & sebelumnya)",
            'prev' => (int) round($prevShuLalu),
            'curr' => (int) round($currShuLalu),
            'is_shu_lalu' => true,
        ];

        // 4. SHU Tahun Berjalan (current fiscal year)
        $pasiva[] = [
            'kode' => '',
            'nama' => 'SHU Tahun Berjalan',
            'prev' => (int) round($prevShuBerjalan),
            'curr' => (int) round($currShuBerjalan),
            'is_shu' => true,
        ];
        
        $revenue = [];
        $allRevCoas = array_unique(array_merge(array_column($prev['revenue'], 'kode'), array_column($curr['revenue'], 'kode')));
        $prevRevByKode = array_column($prev['revenue'], null, 'kode');
        $currRevByKode = array_column($curr['revenue'], null, 'kode');
        foreach ($allRevCoas as $kode) {
            $p = $prevRevByKode[$kode] ?? ['nama' => $currRevByKode[$kode]['nama'], 'amount' => 0];
            $c = $currRevByKode[$kode] ?? ['nama' => $prevRevByKode[$kode]['nama'], 'amount' => 0];
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $detail = $kode === '4-1000' ? $this->mergeDetailPeriods($prevDetail['revenue'], $currDetail['revenue']) : [];
                $revenue[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'curr' => (int) round($c['amount']),
                    'detail' => $detail,
                ];
            }
        }
        usort($revenue, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $expense = [];
        $allExpCoas = array_unique(array_merge(array_column($prev['expense'], 'kode'), array_column($curr['expense'], 'kode')));
        $prevExpByKode = array_column($prev['expense'], null, 'kode');
        $currExpByKode = array_column($curr['expense'], null, 'kode');
        foreach ($allExpCoas as $kode) {
            $p = $prevExpByKode[$kode] ?? ['nama' => $currExpByKode[$kode]['nama'], 'amount' => 0];
            $c = $currExpByKode[$kode] ?? ['nama' => $prevExpByKode[$kode]['nama'], 'amount' => 0];
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $detail = match($kode) {
                    '5-1000' => $this->mergeDetailPeriods($prevDetail['expense'], $currDetail['expense']),
                    '5-1800' => $this->mergeDetailPeriods($prevDetail['cogs'], $currDetail['cogs']),
                    default => [],
                };
                $expense[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'curr' => (int) round($c['amount']),
                    'detail' => $detail,
                ];
            }
        }
        usort($expense, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $storeName = \App\Models\AppSetting::where('key', 'app_name')->value('value') ?? 'Tumbas POS';

        return [
            'store_name' => $storeName,
            'as_of_date' => \Carbon\Carbon::parse($asOfDate)->translatedFormat('d F Y'),
            'prev_label' => \Carbon\Carbon::parse($previousMonthEnd)->format('M-y'),
            'curr_label' => \Carbon\Carbon::parse($asOfDate)->format('M-y'),
            'assets' => $assets,
            'total_assets' => [
                'prev' => (int) round($prev['total_assets']),
                'curr' => (int) round($curr['total_assets']),
            ],
            'pasiva' => $pasiva,
            'total_pasiva' => [
                'prev' => (int) round($prev['total_liabilities'] + $prev['total_equity'] + $prevShu),
                'curr' => (int) round($curr['total_liabilities'] + $curr['total_equity'] + $currShu),
            ],
            'revenue' => $revenue,
            'total_revenue' => [
                'prev' => (int) round($prev['total_revenue']),
                'curr' => (int) round($curr['total_revenue']),
            ],
            'expense' => $expense,
            'total_expense' => [
                'prev' => (int) round($prev['total_expense']),
                'curr' => (int) round($curr['total_expense']),
            ],
            'shu' => [
                'prev' => (int) round($prevShu),
                'curr' => (int) round($currShu),
                'prev_lalu' => (int) round($prevShuLalu),
                'curr_lalu' => (int) round($currShuLalu),
                'prev_berjalan' => (int) round($prevShuBerjalan),
                'curr_berjalan' => (int) round($currShuBerjalan),
                'prior_year_label' => "Tahun {$priorYear} & sebelumnya",
            ],
        ];
    }

    private function computeBalances(string $asOfDate): array
    {
        $gl = GeneralLedger::select(
                DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                DB::raw('SUM(debit) as d'),
                DB::raw('SUM(credit) as c')
            )
            ->whereDate('transaction_date', '<=', $asOfDate)
            ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
            ->get();

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->whereDate('manual_journals.transaction_date', '<=', $asOfDate)
            ->where('manual_journals.status', 'posted')
            ->groupBy('manual_journal_lines.chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        $mappingMap = TransactionCoaMapping::pluck('chart_of_account_uid', 'uid')->toArray();

        $glByCoa = [];
        foreach ($gl as $row) {
            $coaUid = $mappingMap[$row->coa_key] ?? $row->coa_key;
            if (!isset($glByCoa[$coaUid])) {
                $glByCoa[$coaUid] = ['d' => 0, 'c' => 0];
            }
            $glByCoa[$coaUid]['d'] += (float) $row->d;
            $glByCoa[$coaUid]['c'] += (float) $row->c;
        }

        $coas = ChartOfAccount::all();
        $assets = []; $liabilities = []; $equity = []; $revenue = []; $expense = [];
        $totalAssets = 0; $totalLiabilities = 0; $totalEquity = 0; $totalRevenue = 0; $totalExpense = 0;

        foreach ($coas as $coa) {
            $d = (float) ($glByCoa[$coa->uid]['d'] ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($glByCoa[$coa->uid]['c'] ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);
            $amount = $coa->saldo_normal === 'debit' ? $d - $c : $c - $d;
            
            $item = ['kode' => $coa->kode, 'nama' => $coa->nama, 'amount' => $amount];

            if ($coa->tipe === 'asset') {
                $assets[] = $item;
                $totalAssets += $amount;
            } elseif ($coa->tipe === 'liability') {
                $liabilities[] = $item;
                $totalLiabilities += $amount;
            } elseif ($coa->tipe === 'equity') {
                $equity[] = $item;
                $totalEquity += $amount;
            } elseif ($coa->tipe === 'revenue') {
                $revenue[] = $item;
                $totalRevenue += $amount;
            } elseif ($coa->tipe === 'expense') {
                $expense[] = $item;
                $totalExpense += $amount;
            }
        }

        return [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'revenue' => $revenue,
            'expense' => $expense,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'total_revenue' => $totalRevenue,
            'total_expense' => $totalExpense,
        ];
    }

    private function categoryBreakdown(string $asOfDate, ?string $fromDate = null): array
    {
        $revenue = SaleItem::join('sales', 'sales.uid', '=', 'sale_items.sale_uid')
            ->join('products', 'products.uid', '=', 'sale_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', 'products.category_uid')
            ->where('sales.status', 'completed')
            ->whereDate('sales.created_at', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('sales.created_at', '>=', $fromDate))
            ->groupBy(DB::raw("COALESCE(initcap(categories.nama), 'Tanpa Kategori')"))
            ->select(DB::raw("COALESCE(initcap(categories.nama), 'Tanpa Kategori') as kategori"), DB::raw('SUM(sale_items.subtotal) as amount'))
            ->get();

        $cogs = SaleItem::join('sales', 'sales.uid', '=', 'sale_items.sale_uid')
            ->join('products', 'products.uid', '=', 'sale_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', 'products.category_uid')
            ->where('sales.status', 'completed')
            ->whereDate('sales.created_at', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('sales.created_at', '>=', $fromDate))
            ->groupBy(DB::raw("COALESCE(initcap(categories.nama), 'Tanpa Kategori')"))
            ->select(DB::raw("COALESCE(initcap(categories.nama), 'Tanpa Kategori') as kategori"), DB::raw('SUM(sale_items.harga_beli * sale_items.kuantitas) as amount'))
            ->get();

        $expense = Expense::join('expense_categories', 'expenses.expense_category_uid', '=', 'expense_categories.uid')
            ->where('expenses.status', '!=', 'void')
            ->whereDate('expenses.tanggal', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('expenses.tanggal', '>=', $fromDate))
            ->groupBy('expense_categories.uid', DB::raw('initcap(expense_categories.nama)'))
            ->select(DB::raw('initcap(expense_categories.nama) as kategori'), DB::raw('SUM(expenses.amount) as amount'))
            ->get();

        return [
            'revenue' => $revenue,
            'cogs' => $cogs,
            'expense' => $expense,
        ];
    }

    private function mergeDetailPeriods($prevRows, $currRows): array
    {
        $prevMap = $prevRows->keyBy('kategori');
        $currMap = $currRows->keyBy('kategori');
        $allCategories = $prevRows->pluck('kategori')->merge($currRows->pluck('kategori'))->unique();

        $result = [];
        foreach ($allCategories as $cat) {
            $result[] = [
                'kategori' => $cat,
                'prev' => (int) round($prevMap[$cat]->amount ?? 0),
                'curr' => (int) round($currMap[$cat]->amount ?? 0),
            ];
        }

        usort($result, function($a, $b) {
            if ($a['kategori'] === 'Tanpa Kategori') return 1;
            if ($b['kategori'] === 'Tanpa Kategori') return -1;
            if ($b['curr'] !== $a['curr']) {
                return $b['curr'] <=> $a['curr'];
            }
            return strcmp($a['kategori'], $b['kategori']);
        });

        return $result;
    }

    private function formatApiDetail($rows, string $normalBalance): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (abs($row->amount) < 0.01) continue;
            $result[] = [
                'kategori' => $row->kategori,
                'debit' => $normalBalance === 'debit' ? (float) $row->amount : 0,
                'credit' => $normalBalance === 'credit' ? (float) $row->amount : 0,
                'amount' => (float) $row->amount,
            ];
        }
        return $result;
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $endDate = $request->filled('as_of_date')
            ? $request->date('as_of_date')->toDateString()
            : ($request->filled('end_date') ? $request->date('end_date')->toDateString() : now()->toDateString());
        $startDate = $request->filled('start_date') ? $request->date('start_date')->toDateString() : null;

        // ponytail: operational rows reference their mapping; group by the resolved CoA
        // (COALESCE of mapping CoA vs direct CoA), then fold into per-CoA buckets in PHP.
        $gl = GeneralLedger::select(
                DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                DB::raw('SUM(debit) as d'),
                DB::raw('SUM(credit) as c')
            )
            ->when($startDate, fn($q) => $q->where('transaction_date', '>=', $startDate))
            ->whereDate('transaction_date', '<=', $endDate)
            ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
            ->get();

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($startDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $startDate))
            ->whereDate('manual_journals.transaction_date', '<=', $endDate)
            ->where('manual_journals.status', 'posted')
            ->groupBy('manual_journal_lines.chart_of_account_uid')
            ->get()
            ->keyBy('chart_of_account_uid');

        // mapping uid -> current CoA uid
        $mappingMap = TransactionCoaMapping::pluck('chart_of_account_uid', 'uid')->toArray();

        $glByCoa = [];
        foreach ($gl as $row) {
            // coa_key is either a mapping uid (resolve) or a direct CoA uid (manual/opening)
            $coaUid = $mappingMap[$row->coa_key] ?? $row->coa_key;
            if (!isset($glByCoa[$coaUid])) {
                $glByCoa[$coaUid] = ['d' => 0, 'c' => 0];
            }
            $glByCoa[$coaUid]['d'] += (float) $row->d;
            $glByCoa[$coaUid]['c'] += (float) $row->c;
        }

        $coas = ChartOfAccount::all();
        $rows = [];
        foreach ($coas as $coa) {
            $d = (float) ($glByCoa[$coa->uid]['d'] ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($glByCoa[$coa->uid]['c'] ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);
            $rows[$coa->uid] = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'saldo_normal' => $coa->saldo_normal,
                'debit' => $d,
                'credit' => $c,
                'amount' => $coa->saldo_normal === 'debit' ? $d - $c : $c - $d,
            ];
        }

        $assets = [];
        $liabilities = [];
        $equity = [];
        $revenue = [];
        $expense = [];
        $totalAssets = 0;
        $totalLiabilities = 0;
        $totalEquity = 0;
        $totalRevenue = 0;
        $totalExpense = 0;

        $fyStart = \Carbon\Carbon::parse($endDate)->startOfYear()->toDateString();
        $detailBreakdown = $this->categoryBreakdown($endDate, $fyStart);

        foreach ($rows as $r) {
            if ($r['tipe'] === 'asset') {
                $assets[] = $r;
                $totalAssets += $r['amount'];
            } elseif ($r['tipe'] === 'liability') {
                $liabilities[] = $r;
                $totalLiabilities += $r['amount'];
            } elseif ($r['tipe'] === 'equity') {
                $equity[] = $r;
                $totalEquity += $r['amount'];
            } elseif ($r['tipe'] === 'revenue') {
                $r['detail'] = $r['kode'] === '4-1000' 
                    ? $this->formatApiDetail($detailBreakdown['revenue'], 'credit') 
                    : [];
                $revenue[] = $r;
                $totalRevenue += $r['amount'];
            } elseif ($r['tipe'] === 'expense') {
                $r['detail'] = match($r['kode']) {
                    '5-1000' => $this->formatApiDetail($detailBreakdown['expense'], 'debit'),
                    '5-1800' => $this->formatApiDetail($detailBreakdown['cogs'], 'debit'),
                    default => [],
                };
                $expense[] = $r;
                $totalExpense += $r['amount'];
            }
        }

        // ponytail: extended equation A + B = K + E + R (assets + expenses = liabilities + equity + revenue)
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity + $totalRevenue;

        // ponytail: fiscal-year SHU split — prior years end at Dec 31 of previous year
        $fyYear = (int) \Carbon\Carbon::parse($endDate)->year;
        $lastYearEnd = \Carbon\Carbon::parse($endDate)->startOfYear()->subDay()->toDateString();
        
        // Compute prior-years SHU (everything up to Dec 31 of last year)
        $priorBalances = $this->computeBalances($lastYearEnd);
        $shuLalu = ($priorBalances['total_revenue'] ?? 0) - ($priorBalances['total_expense'] ?? 0);
        $shuTotal = $totalRevenue - $totalExpense;
        $shuBerjalan = $shuTotal - $shuLalu;

        return response()->json([
            'data' => [
                'as_of_date' => $endDate,
                'assets' => [
                    'items' => $assets,
                    'total_assets' => $totalAssets,
                ],
                'liabilities' => [
                    'items' => $liabilities,
                    'total_liabilities' => $totalLiabilities,
                ],
                'equity' => [
                    'items' => $equity,
                    'total_equity' => $totalEquity,
                ],
                'revenue' => [
                    'items' => $revenue,
                    'total_revenue' => $totalRevenue,
                ],
                'expense' => [
                    'items' => $expense,
                    'total_expense' => $totalExpense,
                ],
                'shu' => [
                    'total' => (float) $shuTotal,
                    'berjalan' => (float) $shuBerjalan,
                    'lalu' => (float) $shuLalu,
                    'lalu_label' => "Tahun " . ($fyYear - 1) . " & sebelumnya",
                ],
                'is_balanced' => abs(($totalAssets + $totalExpense) - $totalLiabilitiesAndEquity) < 0.01,
            ],
            'message' => 'Neraca berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
