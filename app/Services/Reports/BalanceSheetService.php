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
    private function filterExpenseDetail($rows): \Illuminate\Support\Collection
    {
        return collect($rows)->filter(fn($r) => ($r->coa_kode ?? '5-1000') === '5-1000');
    }

    private function getShuLaluCoaUid(): ?string
    {
        $mappedCoaUid = TransactionCoaMapping::where('transaction_type', 'equity')
            ->where('slot', 'shu_prior_years')
            ->value('chart_of_account_uid');

        if ($mappedCoaUid) {
            return $mappedCoaUid;
        }

        return ChartOfAccount::where('kode', '3-1200')->value('uid');
    }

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

        // ponytail: laba rugi section = current fiscal year only (matches detail pages)
        $currFy = $this->computeBalances($asOfDate, $currFyStart);
        $prevFy = $this->computeBalances($previousMonthEnd, $prevFyStart);

        $currDetail = $this->categoryBreakdown($asOfDate, $currFyStart);
        $prevDetail = $this->categoryBreakdown($previousMonthEnd, $prevFyStart);

        // ponytail: in-transit stock (1-1350) is per store, so its row can drill down
        // per toko. Full-history balance (no fromDate) so sub-rows sum to the row.
        $currStokBreakdown = $this->mutasiStokStoreBreakdown($asOfDate);
        $prevStokBreakdown = $this->mutasiStokStoreBreakdown($previousMonthEnd);

        $currShu = $curr['total_revenue'] - $curr['total_expense'];
        $prevShu = $prev['total_revenue'] - $prev['total_expense'];

        // ponytail: split SHU into prior-years and current-fiscal-year
        $currShuLalu = $currPrior['total_revenue'] - $currPrior['total_expense'];
        $currShuBerjalan = $currShu - $currShuLalu;

        $prevShuLalu = $prevPrior['total_revenue'] - $prevPrior['total_expense'];
        $prevShuBerjalan = $prevShu - $prevShuLalu;

        // Current month movement (from start of current month to as_of_date)
        $monthStart = \Carbon\Carbon::parse($asOfDate)->startOfMonth()->toDateString();
        $monthRows = $this->ledgerRows($asOfDate, $monthStart);
        $monthRowsByKode = [];
        $monthRevenueTotal = 0;
        $monthExpenseTotal = 0;

        foreach ($monthRows as $r) {
            $monthRowsByKode[$r['kode']] = $r;
            if ($r['tipe'] === 'revenue') {
                $monthRevenueTotal += $r['amount'];
            } elseif ($r['tipe'] === 'expense') {
                $monthExpenseTotal += $r['amount'];
            }
        }

        $priorYear = \Carbon\Carbon::parse($asOfDate)->subYear()->year;

        $assets = [];
        $totalAssetsDebit = 0;
        $totalAssetsCredit = 0;
        $allAssetCoas = array_unique(array_merge(array_column($prev['assets'], 'kode'), array_column($curr['assets'], 'kode')));
        $prevAssetsByKode = array_column($prev['assets'], null, 'kode');
        $currAssetsByKode = array_column($curr['assets'], null, 'kode');

        foreach ($allAssetCoas as $kode) {
            $p = $prevAssetsByKode[$kode] ?? ['nama' => $currAssetsByKode[$kode]['nama'], 'amount' => 0];
            $c = $currAssetsByKode[$kode] ?? ['nama' => $prevAssetsByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalAssetsDebit += $debit;
            $totalAssetsCredit += $credit;
            
            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $assets[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'tipe' => $c['tipe'] ?? 'asset',
                    'saldo_normal' => $c['saldo_normal'] ?? 'debit',
                    'prev' => (int) round($p['amount']),
                    'debit' => $debit,
                    'credit' => $credit,
                    'curr' => (int) round($c['amount']),
                    'detail' => $kode === '1-1350' ? $this->mergeStorePeriods($prevStokBreakdown, $currStokBreakdown) : [],
                ];
            }
        }
        
        // sort by kode
        usort($assets, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $pasiva = [];
        $totalPasivaDebit = 0;
        $totalPasivaCredit = 0;
        
        // 1. Liabilities
        $allLiabCoas = array_unique(array_merge(array_column($prev['liabilities'], 'kode'), array_column($curr['liabilities'], 'kode')));
        $prevLiabByKode = array_column($prev['liabilities'], null, 'kode');
        $currLiabByKode = array_column($curr['liabilities'], null, 'kode');
        $liabilitiesItems = [];
        foreach ($allLiabCoas as $kode) {
            $p = $prevLiabByKode[$kode] ?? ['nama' => $currLiabByKode[$kode]['nama'], 'amount' => 0];
            $c = $currLiabByKode[$kode] ?? ['nama' => $prevLiabByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalPasivaDebit += $debit;
            $totalPasivaCredit += $credit;

            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $liabilitiesItems[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'debit' => $debit,
                    'credit' => $credit,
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
        $shuLaluItems = [];
        $shuLaluCoaUid = $this->getShuLaluCoaUid();
        $shuLaluKode = $shuLaluCoaUid ? (ChartOfAccount::where('uid', $shuLaluCoaUid)->value('kode') ?? '3-1200') : '3-1200';

        foreach ($allEquityCoas as $kode) {
            $p = $prevEqByKode[$kode] ?? ['nama' => $currEqByKode[$kode]['nama'], 'amount' => 0];
            $c = $currEqByKode[$kode] ?? ['nama' => $prevEqByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalPasivaDebit += $debit;
            $totalPasivaCredit += $credit;

            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $isShuLalu = $kode === $shuLaluKode;
                $row = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'debit' => $debit,
                    'credit' => $credit,
                    'curr' => (int) round($c['amount']),
                    'is_shu_lalu' => $isShuLalu,
                ];

                if ($isShuLalu) {
                    $shuLaluItems[] = $row;
                } else {
                    $equityItems[] = $row;
                }
            }
        }
        usort($equityItems, fn($a, $b) => strcmp($a['kode'], $b['kode']));
        foreach ($equityItems as $item) $pasiva[] = $item;
        foreach ($shuLaluItems as $item) $pasiva[] = $item;

        // 3. SHU Tahun Lalu (accumulated from prior fiscal years)
        $pasiva[] = [
            'kode' => '',
            'nama' => 'SHU Tahun Lalu',
            'prev' => (int) round($prevShuLalu),
            'curr' => (int) round($currShuLalu),
            'is_shu_lalu' => true,
        ];

        // ponytail: yearly SHU breakdown goes in a separate detail table, not sub-rows
        // inside the balance sheet. Yearly SHU is a fixed historical fact, so both
        // columns show the same value unless the year doesn't exist in the prev
        // period's set (January edge case).
        $prevShuLaluDetail = $this->computeShuByYear($previousMonthEnd);
        $currShuLaluDetail = $this->computeShuByYear($asOfDate);
        $shuLaluByYear = [];
        foreach ($prevShuLaluDetail as $item) {
            $shuLaluByYear[$item['tahun']] = ['prev' => $item['amount'], 'curr' => 0];
        }
        foreach ($currShuLaluDetail as $item) {
            $shuLaluByYear[$item['tahun']]['curr'] = $item['amount'];
        }
        krsort($shuLaluByYear); // newest first

        $shuLaluDetail = [];
        foreach ($shuLaluByYear as $tahun => $v) {
            $shuLaluDetail[] = [
                'tahun' => $tahun,
                'prev' => (int) round($v['prev']),
                'curr' => (int) round($v['curr']),
            ];
        }

        // 4. SHU Tahun Berjalan (current fiscal year)
        // Movement of SHU in current month = current month's expenses (debit impact) & revenue (credit impact)
        $monthShuDebit = (int) round($monthExpenseTotal);
        $monthShuCredit = (int) round($monthRevenueTotal);
        $totalPasivaDebit += $monthShuDebit;
        $totalPasivaCredit += $monthShuCredit;

        $pasiva[] = [
            'kode' => '',
            'nama' => 'SHU Tahun Berjalan',
            'prev' => (int) round($prevShuBerjalan),
            'debit' => $monthShuDebit,
            'credit' => $monthShuCredit,
            'curr' => (int) round($currShuBerjalan),
            'is_shu' => true,
        ];
        
        $revenue = [];
        $totalRevenueDebit = 0;
        $totalRevenueCredit = 0;
        $allRevCoas = array_unique(array_merge(array_column($prevFy['revenue'], 'kode'), array_column($currFy['revenue'], 'kode')));
        $prevRevByKode = array_column($prevFy['revenue'], null, 'kode');
        $currRevByKode = array_column($currFy['revenue'], null, 'kode');
        foreach ($allRevCoas as $kode) {
            $p = $prevRevByKode[$kode] ?? ['nama' => $currRevByKode[$kode]['nama'], 'amount' => 0];
            $c = $currRevByKode[$kode] ?? ['nama' => $prevRevByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalRevenueDebit += $debit;
            $totalRevenueCredit += $credit;

            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $detail = $kode === '4-1000' ? $this->mergeDetailPeriods($prevDetail['revenue'], $currDetail['revenue']) : [];
                $revenue[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'debit' => $debit,
                    'credit' => $credit,
                    'curr' => (int) round($c['amount']),
                    'detail' => $detail,
                ];
            }
        }
        usort($revenue, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $expense = [];
        $totalExpenseDebit = 0;
        $totalExpenseCredit = 0;
        $allExpCoas = array_unique(array_merge(array_column($prevFy['expense'], 'kode'), array_column($currFy['expense'], 'kode')));
        $prevExpByKode = array_column($prevFy['expense'], null, 'kode');
        $currExpByKode = array_column($currFy['expense'], null, 'kode');
        foreach ($allExpCoas as $kode) {
            $p = $prevExpByKode[$kode] ?? ['nama' => $currExpByKode[$kode]['nama'], 'amount' => 0];
            $c = $currExpByKode[$kode] ?? ['nama' => $prevExpByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalExpenseDebit += $debit;
            $totalExpenseCredit += $credit;

            if (abs($p['amount']) >= 1 || abs($c['amount']) >= 1) {
                $detail = match($kode) {
                    '5-1000' => $this->mergeDetailPeriods($this->filterExpenseDetail($prevDetail['expense']), $this->filterExpenseDetail($currDetail['expense'])),
                    '5-1800' => $this->mergeDetailPeriods($prevDetail['cogs'], $currDetail['cogs']),
                    default => [],
                };
                $expense[] = [
                    'kode' => $kode,
                    'nama' => $c['nama'],
                    'prev' => (int) round($p['amount']),
                    'debit' => $debit,
                    'credit' => $credit,
                    'curr' => (int) round($c['amount']),
                    'detail' => $detail,
                ];
            }
        }
        usort($expense, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        $storeName = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Mitrasova POS');

        return [
            'store_name' => $storeName,
            'as_of_date' => \Carbon\Carbon::parse($asOfDate)->translatedFormat('d F Y'),
            'prev_label' => \Carbon\Carbon::parse($previousMonthEnd)->format('M-y'),
            'curr_label' => \Carbon\Carbon::parse($asOfDate)->format('M-y'),
            'assets' => $assets,
            'total_assets' => [
                'prev' => (int) round($prev['total_assets']),
                'debit' => $totalAssetsDebit,
                'credit' => $totalAssetsCredit,
                'curr' => (int) round($curr['total_assets']),
            ],
            'pasiva' => $pasiva,
            'shu_lalu_detail' => $shuLaluDetail,
            'total_pasiva' => [
                'prev' => (int) round($prev['total_liabilities'] + $prev['total_equity'] + $prevShuBerjalan),
                'debit' => $totalPasivaDebit,
                'credit' => $totalPasivaCredit,
                'curr' => (int) round($curr['total_liabilities'] + $curr['total_equity'] + $currShuBerjalan),
            ],
            'revenue' => $revenue,
            'total_revenue' => [
                'prev' => (int) round($prevFy['total_revenue']),
                'debit' => $totalRevenueDebit,
                'credit' => $totalRevenueCredit,
                'curr' => (int) round($currFy['total_revenue']),
            ],
            'expense' => $expense,
            'total_expense' => [
                'prev' => (int) round($prevFy['total_expense']),
                'debit' => $totalExpenseDebit,
                'credit' => $totalExpenseCredit,
                'curr' => (int) round($currFy['total_expense']),
            ],
            'shu' => [
                'prev' => (int) round($prevShu),
                'curr' => (int) round($currShu),
                'prev_lalu' => (int) round($prevShuLalu),
                'curr_lalu' => (int) round($currShuLalu),
                'prev_berjalan' => (int) round($prevShuBerjalan),
                'debit_berjalan' => $monthShuDebit,
                'credit_berjalan' => $monthShuCredit,
                'curr_berjalan' => (int) round($currShuBerjalan),
                'prior_year_label' => "Tahun {$priorYear} & sebelumnya",
            ],
        ];
    }

    private function computeBalances(string $asOfDate, ?string $fromDate = null): array
    {
        $gl = GeneralLedger::select(
                DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                DB::raw('SUM(debit) as d'),
                DB::raw('SUM(credit) as c')
            )
            ->when($fromDate, fn($q) => $q->whereDate('transaction_date', '>=', $fromDate))
            ->whereDate('transaction_date', '<=', $asOfDate)
            ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
            ->get();

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($fromDate, fn($q) => $q->whereDate('manual_journals.transaction_date', '>=', $fromDate))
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

        // Hitung akumulasi kalkulasi SHU tahun-tahun sebelumnya untuk akun 3-1200
        $shuLaluPrior = 0;
        $lastYearEnd = \Carbon\Carbon::parse($asOfDate)->startOfYear()->subDay()->toDateString();
        if ($asOfDate > $lastYearEnd) {
            $priorRevenue = 0;
            $priorExpense = 0;
            $priorGl = GeneralLedger::select(
                    DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                    DB::raw('SUM(debit) as d'),
                    DB::raw('SUM(credit) as c')
                )
                ->whereDate('transaction_date', '<=', $lastYearEnd)
                ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
                ->get();

            $priorMj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
                ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
                ->whereDate('manual_journals.transaction_date', '<=', $lastYearEnd)
                ->where('manual_journals.status', 'posted')
                ->groupBy('manual_journal_lines.chart_of_account_uid')
                ->get()
                ->keyBy('chart_of_account_uid');

            $priorGlByCoa = [];
            foreach ($priorGl as $row) {
                $coaUid = $mappingMap[$row->coa_key] ?? $row->coa_key;
                if (!isset($priorGlByCoa[$coaUid])) {
                    $priorGlByCoa[$coaUid] = ['d' => 0, 'c' => 0];
                }
                $priorGlByCoa[$coaUid]['d'] += (float) $row->d;
                $priorGlByCoa[$coaUid]['c'] += (float) $row->c;
            }

            foreach ($coas as $coa) {
                if ($coa->tipe === 'revenue' || $coa->tipe === 'expense') {
                    $d = (float) ($priorGlByCoa[$coa->uid]['d'] ?? 0) + (float) ($priorMj[$coa->uid]->d ?? 0);
                    $c = (float) ($priorGlByCoa[$coa->uid]['c'] ?? 0) + (float) ($priorMj[$coa->uid]->c ?? 0);
                    $amount = $coa->saldo_normal === 'debit' ? $d - $c : $c - $d;
                    if ($coa->tipe === 'revenue') {
                        $priorRevenue += $amount;
                    } else {
                        $priorExpense += $amount;
                    }
                }
            }
            $shuLaluPrior = $priorRevenue - $priorExpense;
        }

        $shuLaluCoaUid = $this->getShuLaluCoaUid();

        foreach ($coas as $coa) {
            $d = (float) ($glByCoa[$coa->uid]['d'] ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($glByCoa[$coa->uid]['c'] ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);

            // Auto-kredit akumulasi SHU tahun lalu ke akun penampung SHU (default 3-1200 / sesuai mapping)
            if ($coa->uid === $shuLaluCoaUid || (!$shuLaluCoaUid && $coa->kode === '3-1200')) {
                $c += $shuLaluPrior;
            }

            $amount = $coa->saldo_normal === 'debit' ? $d - $c : $c - $d;
            
            $item = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'saldo_normal' => $coa->saldo_normal,
                'amount' => $amount,
            ];

            if ($coa->tipe === 'asset') {
                $assets[] = $item;
                $totalAssets += ($coa->saldo_normal === 'debit' ? $amount : -$amount);
            } elseif ($coa->tipe === 'liability') {
                $liabilities[] = $item;
                $totalLiabilities += ($coa->saldo_normal === 'kredit' ? $amount : -$amount);
            } elseif ($coa->tipe === 'equity') {
                $equity[] = $item;
                $totalEquity += ($coa->saldo_normal === 'kredit' ? $amount : -$amount);
            } elseif ($coa->tipe === 'revenue') {
                $revenue[] = $item;
                $totalRevenue += ($coa->saldo_normal === 'kredit' ? $amount : -$amount);
            } elseif ($coa->tipe === 'expense') {
                $expense[] = $item;
                $totalExpense += ($coa->saldo_normal === 'debit' ? $amount : -$amount);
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

    // ponytail: yearly SHU for prior fiscal years. 2 GROUP BY queries (GL + manual
    // journals) instead of N computeBalances() calls; revenue - expense per year.
    private function computeShuByYear(string $asOfDate): array
    {
        $fyYear = (int) \Carbon\Carbon::parse($asOfDate)->year;

        // ponytail: portable year expression — EXTRACT on postgres, strftime on sqlite
        // (tests run on sqlite). Same result, keeps computeShuByYear() runnable in CI.
        $yearGl = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', general_ledger.transaction_date) AS INTEGER)"
            : "EXTRACT(YEAR FROM general_ledger.transaction_date)::int";
        $yearMj = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', manual_journals.transaction_date) AS INTEGER)"
            : "EXTRACT(YEAR FROM manual_journals.transaction_date)::int";

        $gl = GeneralLedger::join('transaction_coa_mappings as tcm', 'tcm.uid', '=', 'general_ledger.transaction_coa_mapping_uid', 'left')
            ->join('chart_of_accounts as coa', DB::raw('coa.uid'), '=', DB::raw('COALESCE(tcm.chart_of_account_uid, general_ledger.chart_of_account_uid)'))
            ->whereIn('coa.tipe', ['revenue', 'expense'])
            ->whereYear('general_ledger.transaction_date', '<', $fyYear)
            ->groupBy(DB::raw($yearGl), 'coa.tipe')
            ->select(
                DB::raw("$yearGl as tahun"),
                'coa.tipe',
                DB::raw('SUM(general_ledger.debit) as d'),
                DB::raw('SUM(general_ledger.credit) as c')
            )
            ->get();

        $mj = ManualJournalLine::join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->join('chart_of_accounts as coa', 'coa.uid', '=', 'manual_journal_lines.chart_of_account_uid')
            ->where('manual_journals.status', 'posted')
            ->whereIn('coa.tipe', ['revenue', 'expense'])
            ->whereYear('manual_journals.transaction_date', '<', $fyYear)
            ->groupBy(DB::raw($yearMj), 'coa.tipe')
            ->select(
                DB::raw("$yearMj as tahun"),
                'coa.tipe',
                DB::raw('SUM(manual_journal_lines.debit) as d'),
                DB::raw('SUM(manual_journal_lines.credit) as c')
            )
            ->get();

        $byYear = [];
        // ponytail: concat, NOT merge — Eloquent merge() rekeys by primary key,
        // collapsing all aggregate rows (uid=null) into one.
        foreach ($gl->concat($mj) as $row) {
            $tahun = (int) $row->tahun;
            $byYear[$tahun]['revenue'] = ($byYear[$tahun]['revenue'] ?? 0) + ($row->tipe === 'revenue' ? (float) $row->c - (float) $row->d : 0);
            $byYear[$tahun]['expense'] = ($byYear[$tahun]['expense'] ?? 0) + ($row->tipe === 'expense' ? (float) $row->d - (float) $row->c : 0);
        }

        ksort($byYear);
        $result = [];
        foreach ($byYear as $tahun => $v) {
            $amount = $v['revenue'] - $v['expense'];
            if (abs($amount) < 0.5) {
                continue;
            }
            $result[] = ['tahun' => $tahun, 'amount' => (int) round($amount)];
        }

        return $result;
    }

    private function categoryBreakdown(string $asOfDate, ?string $fromDate = null): array
    {
        $kategori = "CASE WHEN categories.uid IS NULL THEN 'Tanpa Kategori' ELSE COALESCE(initcap(parent_categories.nama), 'Lain Lain') END";

        $storeUid = \App\Support\StoreContext::uid();

        $revenue = SaleItem::join('sales', 'sales.uid', '=', 'sale_items.sale_uid')
            ->join('products', 'products.uid', '=', 'sale_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', 'products.category_uid')
            ->leftJoin('category_parent_category', 'category_parent_category.category_uid', '=', 'categories.uid')
            ->leftJoin('parent_categories', function($join) use ($storeUid) {
                $join->on('parent_categories.uid', '=', 'category_parent_category.parent_category_uid')
                     ->where('parent_categories.store_uid', '=', $storeUid);
            })
            ->where('sales.status', 'completed')
            ->whereDate('sales.created_at', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('sales.created_at', '>=', $fromDate))
            ->groupBy(DB::raw($kategori))
            ->select(DB::raw("$kategori as kategori"), DB::raw('SUM(sale_items.subtotal - sale_items.diskon_item) as amount'))
            ->get();

        $cogs = SaleItem::join('sales', 'sales.uid', '=', 'sale_items.sale_uid')
            ->join('products', 'products.uid', '=', 'sale_items.product_uid')
            ->leftJoin('categories', 'categories.uid', '=', 'products.category_uid')
            ->leftJoin('category_parent_category', 'category_parent_category.category_uid', '=', 'categories.uid')
            ->leftJoin('parent_categories', function($join) use ($storeUid) {
                $join->on('parent_categories.uid', '=', 'category_parent_category.parent_category_uid')
                     ->where('parent_categories.store_uid', '=', $storeUid);
            })
            ->where('sales.status', 'completed')
            ->whereDate('sales.created_at', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('sales.created_at', '>=', $fromDate))
            ->groupBy(DB::raw($kategori))
            ->select(DB::raw("$kategori as kategori"), DB::raw('SUM(sale_items.harga_beli * sale_items.kuantitas) as amount'))
            ->get();

        $expense = Expense::join('expense_categories', 'expenses.expense_category_uid', '=', 'expense_categories.uid')
            ->leftJoin('chart_of_accounts as exp_coa', 'exp_coa.uid', '=', 'expense_categories.chart_of_account_uid')
            ->where('expenses.status', '!=', 'void')
            ->whereDate('expenses.tanggal', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('expenses.tanggal', '>=', $fromDate))
            ->groupBy('expense_categories.uid', DB::raw('initcap(expense_categories.nama)'), 'exp_coa.kode')
            ->select(DB::raw('initcap(expense_categories.nama) as kategori'), DB::raw('exp_coa.kode as coa_kode'), DB::raw('SUM(expenses.amount) as amount'))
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

    // ponytail: in-transit stock (movement_intransit → 1-1350) is booked per store, so
    // the row drills down per store PAIR (net of both directions) instead of a bare store:
    // a transfer_out posts Dr 1-1350 at the source ("Pusat → Cabang" debit), a
    // transfer_in posts Cr 1-1350 at the destination ("Cabang → Pusat" credit);
    // opposite routes fold into one "Pusat ↔ Cabang" row carrying the net balance.
    private function mutasiStokStoreBreakdown(string $asOfDate): array
    {
        $intransitUids = TransactionCoaMapping::where('slot', 'movement_intransit')->pluck('uid');

        $query = GeneralLedger::select(
                'st.store_uid_source', 'src.nama as source_nama',
                'st.store_uid_destination', 'dst.nama as dest_nama',
                DB::raw('SUM(general_ledger.debit) as d'),
                DB::raw('SUM(general_ledger.credit) as c')
            )
            ->join('stock_movements as sm', 'sm.uid', '=', 'general_ledger.reference_uid')
            ->join('stock_transfers as st', 'st.uid', '=', DB::raw('CAST(sm.referensi_uid AS TEXT)'))
            ->leftJoin('stores as src', 'src.uid', '=', 'st.store_uid_source')
            ->leftJoin('stores as dst', 'dst.uid', '=', 'st.store_uid_destination')
            ->whereIn('general_ledger.transaction_coa_mapping_uid', $intransitUids)
            ->whereDate('general_ledger.transaction_date', '<=', $asOfDate);

        // ponytail: GL carries a BelongsToStore global scope, so a bound StoreContext
        // already scopes rows to the active store; the explicit filter keeps single-
        // store/consolidated calls from leaking other stores' routes.
        if (\App\Support\StoreContext::enabled() && \App\Support\StoreContext::uid()) {
            $query->where('general_ledger.store_uid', \App\Support\StoreContext::uid());
        }

        $rows = $query->groupBy('st.store_uid_source', 'src.nama', 'st.store_uid_destination', 'dst.nama')->get();

        // ponytail: fold both directions into ONE row per store pair ("A ↔ B") but keep
        // each direction's debit/credit visible: debit = total Dr to 1-1350 for the pair
        // (stock sent), credit = total Cr to 1-1350 (stock received), amount = net balance.
        // A pair whose transfer was fully sent AND received in the period nets to zero but
        // must stay visible (debit == credit) so the row total matches the account header.
        // Pair key is uid-sorted so prev/curr period merges stay stable; display names are
        // alphabetized so the label reads "Toko A ↔ Toko B" deterministically.
        $result = [];
        $index = [];
        foreach ($rows as $row) {
            $d = (float) $row->d;
            $c = (float) $row->c;
            $amount = $d - $c;
            if (abs($d) < 0.5 && abs($c) < 0.5) continue;
            $a = (string) $row->store_uid_source;
            $b = (string) $row->store_uid_destination;
            $key = $a <= $b ? $a . '|' . $b : $b . '|' . $a;
            $names = [$row->source_nama ?? 'Tanpa Toko', $row->dest_nama ?? 'Tanpa Toko'];
            sort($names, SORT_STRING);
            $display = $names[0] . ' ↔ ' . $names[1];
            if (!isset($index[$key])) {
                $index[$key] = count($result);
                $result[] = ['store_uid' => $key, 'store_name' => $display, 'debit' => 0.0, 'credit' => 0.0, 'amount' => 0.0];
            }
            $result[$index[$key]]['debit'] += $d;
            $result[$index[$key]]['credit'] += $c;
            $result[$index[$key]]['amount'] += $amount;
        }
        usort($result, fn($a, $b) => strcmp($a['store_name'], $b['store_name']));

        return $result;
    }

    private function mergeStorePeriods(array $prevRows, array $currRows): array
    {
        $prevMap = collect($prevRows)->keyBy('store_uid');
        $currMap = collect($currRows)->keyBy('store_uid');
        $allUids = collect($prevRows)->pluck('store_uid')->merge(collect($currRows)->pluck('store_uid'))->unique();

        $result = [];
        foreach ($allUids as $uid) {
            $p = $prevMap[$uid] ?? null;
            $c = $currMap[$uid] ?? null;
            $prev = (int) round($p['amount'] ?? 0);
            $curr = (int) round($c['amount'] ?? 0);
            // ponytail: print only carries balances — a pair whose transfer was fully
            // sent+received nets to 0 in both periods and has nothing to print.
            if ($prev === 0 && $curr === 0) continue;
            $result[] = [
                'store_name' => $c['store_name'] ?? $p['store_name'] ?? 'Tanpa Toko',
                'prev' => $prev,
                'curr' => $curr,
            ];
        }
        usort($result, fn($a, $b) => strcmp($a['store_name'], $b['store_name']));

        return $result;
    }

    private function formatStoreDetail(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            // Keep a pair row visible as long as ANY activity exists (debit or credit),
            // even when the two directions net out to zero.
            if (abs($row['debit']) + abs($row['credit']) < 0.01) continue;
            $result[] = [
                'kategori' => $row['store_name'],
                'debit' => (float) $row['debit'],
                'credit' => (float) $row['credit'],
                'amount' => (float) $row['amount'],
            ];
        }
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

        // ponytail: fiscal-year boundary for the laba rugi section — prior years end at Dec 31 of previous year
        $fyYear = (int) \Carbon\Carbon::parse($endDate)->year;
        $lastYearEnd = \Carbon\Carbon::parse($endDate)->startOfYear()->subDay()->toDateString();
        $fyStart = \Carbon\Carbon::parse($endDate)->startOfYear()->toDateString();

        // balance-sheet positions + SHU totals span the full ledger history (or explicit start_date)
        $rows = $this->ledgerRows($endDate, $startDate);
        // ponytail: laba rugi section shows only the current fiscal year (matches print blade)
        $fyRows = $this->ledgerRows($endDate, $fyStart);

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
        $fyTotalRevenue = 0;
        $fyTotalExpense = 0;

        $fyDetail = $this->categoryBreakdown($endDate, $fyStart);

        foreach ($rows as $r) {
            $coaSaldoNormal = $r['saldo_normal'] ?? 'debit';
            if ($r['tipe'] === 'asset') {
                $r['detail'] = $r['kode'] === '1-1350' ? $this->formatStoreDetail($this->mutasiStokStoreBreakdown($endDate)) : [];
                $assets[] = $r;
                $totalAssets += ($coaSaldoNormal === 'debit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'liability') {
                $liabilities[] = $r;
                $totalLiabilities += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'equity') {
                $equity[] = $r;
                $totalEquity += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'revenue') {
                $r['detail'] = $r['kode'] === '4-1000'
                    ? $this->formatApiDetail($fyDetail['revenue'], 'credit')
                    : [];
                $revenue[] = $r;
                $totalRevenue += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'expense') {
                $r['detail'] = match($r['kode']) {
                    '5-1000' => $this->formatApiDetail($this->filterExpenseDetail($fyDetail['expense']), 'debit'),
                    '5-1800' => $this->formatApiDetail($fyDetail['cogs'], 'debit'),
                    default => [],
                };
                $expense[] = $r;
                $totalExpense += ($coaSaldoNormal === 'debit' ? $r['amount'] : -$r['amount']);
            }
        }

        foreach ($fyRows as $r) {
            $coaSaldoNormal = $r['saldo_normal'] ?? 'debit';
            if ($r['tipe'] === 'revenue') {
                $r['detail'] = $r['kode'] === '4-1000'
                    ? $this->formatApiDetail($fyDetail['revenue'], 'credit')
                    : [];
                $revenue[] = $r;
                $fyTotalRevenue += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'expense') {
                $r['detail'] = match($r['kode']) {
                    '5-1000' => $this->formatApiDetail($this->filterExpenseDetail($fyDetail['expense']), 'debit'),
                    '5-1800' => $this->formatApiDetail($fyDetail['cogs'], 'debit'),
                    default => [],
                };
                $expense[] = $r;
                $fyTotalExpense += ($coaSaldoNormal === 'debit' ? $r['amount'] : -$r['amount']);
            }
        }

        // ponytail: extended equation with mapped SHU account as prior SHU:
        // A + B_fy = L + E + R_fy where E already includes mapped SHU (prior revenue - prior expense)
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquity + $fyTotalRevenue;
        $totalAssetsAndExpenses = $totalAssets + $fyTotalExpense;

        // Compute prior-years SHU (everything up to Dec 31 of last year)
        $priorBalances = $this->computeBalances($lastYearEnd);
        $shuLalu = ($priorBalances['total_revenue'] ?? 0) - ($priorBalances['total_expense'] ?? 0);
        $shuTotal = $totalRevenue - $totalExpense;
        $shuBerjalan = $shuTotal - $shuLalu;

        // Ambil saldo akun SHU Tahun Lalu aktual (yang sudah mencakup auto-kredit + jurnal manual)
        $shuLaluCoaUid = $this->getShuLaluCoaUid();
        $shuLaluKode = $shuLaluCoaUid ? (ChartOfAccount::where('uid', $shuLaluCoaUid)->value('kode') ?? '3-1200') : '3-1200';
        $shuLaluActual = 0;
        foreach ($equity as $eq) {
            if ($eq['kode'] === $shuLaluKode) {
                $shuLaluActual = $eq['amount'];
                break;
            }
        }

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
                    'total_revenue' => (float) $fyTotalRevenue,
                ],
                'expense' => [
                    'items' => $expense,
                    'total_expense' => (float) $fyTotalExpense,
                ],
                'shu' => [
                    'total' => (float) ($shuLaluActual + $shuBerjalan),
                    'berjalan' => (float) $shuBerjalan,
                    'lalu' => (float) $shuLaluActual,
                    'lalu_label' => "Tahun " . ($fyYear - 1) . " & sebelumnya",
                    'lalu_detail' => $this->computeShuByYear($endDate),
                ],
                'is_balanced' => abs($totalAssetsAndExpenses - $totalLiabilitiesAndEquity) < 0.01,
            ],
            'message' => 'Neraca berhasil diambil.',
            'status' => 'success',
        ], 200);
    }

    // ponytail: operational rows reference their mapping; group by the resolved CoA
    // (COALESCE of mapping CoA vs direct CoA), then fold into per-CoA buckets in PHP.
    private function ledgerRows(string $endDate, ?string $fromDate): array
    {
        $gl = GeneralLedger::select(
                DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                DB::raw('SUM(debit) as d'),
                DB::raw('SUM(credit) as c')
            )
            ->when($fromDate, fn($q) => $q->where('transaction_date', '>=', $fromDate))
            ->whereDate('transaction_date', '<=', $endDate)
            ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
            ->get();

        $mj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
            ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
            ->when($fromDate, fn($q) => $q->where('manual_journals.transaction_date', '>=', $fromDate))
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

        // Hitung akumulasi kalkulasi SHU tahun-tahun sebelumnya untuk akun 3-1200 (hanya untuk saldo kumulatif)
        $shuLaluPrior = 0;
        $lastYearEnd = \Carbon\Carbon::parse($endDate)->startOfYear()->subDay()->toDateString();
        if (!$fromDate && $endDate > $lastYearEnd) {
            $priorRevenue = 0;
            $priorExpense = 0;
            $priorGl = GeneralLedger::select(
                    DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid) as coa_key'),
                    DB::raw('SUM(debit) as d'),
                    DB::raw('SUM(credit) as c')
                )
                ->whereDate('transaction_date', '<=', $lastYearEnd)
                ->groupBy(DB::raw('COALESCE(transaction_coa_mapping_uid, chart_of_account_uid)'))
                ->get();

            $priorMj = ManualJournalLine::select('manual_journal_lines.chart_of_account_uid', DB::raw('SUM(manual_journal_lines.debit) as d'), DB::raw('SUM(manual_journal_lines.credit) as c'))
                ->join('manual_journals', 'manual_journals.uid', '=', 'manual_journal_lines.manual_journal_uid')
                ->whereDate('manual_journals.transaction_date', '<=', $lastYearEnd)
                ->where('manual_journals.status', 'posted')
                ->groupBy('manual_journal_lines.chart_of_account_uid')
                ->get()
                ->keyBy('chart_of_account_uid');

            $priorGlByCoa = [];
            foreach ($priorGl as $row) {
                $coaUid = $mappingMap[$row->coa_key] ?? $row->coa_key;
                if (!isset($priorGlByCoa[$coaUid])) {
                    $priorGlByCoa[$coaUid] = ['d' => 0, 'c' => 0];
                }
                $priorGlByCoa[$coaUid]['d'] += (float) $row->d;
                $priorGlByCoa[$coaUid]['c'] += (float) $row->c;
            }

            foreach ($coas as $coa) {
                if ($coa->tipe === 'revenue' || $coa->tipe === 'expense') {
                    $d = (float) ($priorGlByCoa[$coa->uid]['d'] ?? 0) + (float) ($priorMj[$coa->uid]->d ?? 0);
                    $c = (float) ($priorGlByCoa[$coa->uid]['c'] ?? 0) + (float) ($priorMj[$coa->uid]->c ?? 0);
                    $amount = $coa->saldo_normal === 'debit' ? $d - $c : $c - $d;
                    if ($coa->tipe === 'revenue') {
                        $priorRevenue += $amount;
                    } else {
                        $priorExpense += $amount;
                    }
                }
            }
            $shuLaluPrior = $priorRevenue - $priorExpense;
        }

        $rows = [];
        $shuLaluCoaUid = $this->getShuLaluCoaUid();

        foreach ($coas as $coa) {
            $d = (float) ($glByCoa[$coa->uid]['d'] ?? 0) + (float) ($mj[$coa->uid]->d ?? 0);
            $c = (float) ($glByCoa[$coa->uid]['c'] ?? 0) + (float) ($mj[$coa->uid]->c ?? 0);

            // Auto-kredit akumulasi SHU tahun lalu ke akun penampung SHU (default 3-1200 / sesuai mapping) hanya pada saldo kumulatif
            if (!$fromDate && ($coa->uid === $shuLaluCoaUid || (!$shuLaluCoaUid && $coa->kode === '3-1200'))) {
                $c += $shuLaluPrior;
            }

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

        return $rows;
    }
}
