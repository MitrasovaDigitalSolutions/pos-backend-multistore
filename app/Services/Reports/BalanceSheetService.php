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
    private function getSaleRevenueCoaKode(): string
    {
        $mappedCoaUid = TransactionCoaMapping::where('transaction_type', 'sale')
            ->where('slot', 'sale_revenue')
            ->value('chart_of_account_uid');

        if ($mappedCoaUid) {
            return ChartOfAccount::where('uid', $mappedCoaUid)->value('kode') ?? '4-1000';
        }

        return '4-1000';
    }

    private function getSaleCogsCoaKode(): string
    {
        $mappedCoaUid = TransactionCoaMapping::where('transaction_type', 'sale')
            ->where('slot', 'sale_cogs')
            ->value('chart_of_account_uid');

        if ($mappedCoaUid) {
            return ChartOfAccount::where('uid', $mappedCoaUid)->value('kode') ?? '5-1800';
        }

        return '5-1800';
    }

    private function getExpenseAccountCoaKode(): string
    {
        $mappedCoaUid = TransactionCoaMapping::where('transaction_type', 'expense')
            ->where('slot', 'expense_account')
            ->value('chart_of_account_uid');

        if ($mappedCoaUid) {
            return ChartOfAccount::where('uid', $mappedCoaUid)->value('kode') ?? '5-1000';
        }

        return '5-1000';
    }

    private function filterExpenseDetail($rows): \Illuminate\Support\Collection
    {
        $expAccountKode = $this->getExpenseAccountCoaKode();
        return collect($rows)->filter(fn($r) => ($r->coa_kode ?? $expAccountKode) === $expAccountKode);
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

        // ponytail: ringkasan omset & perputaran barang comparison = monthly (current month vs previous month)
        $prevMonthStart = \Carbon\Carbon::parse($previousMonthEnd)->startOfMonth()->toDateString();
        $currMonthStart = \Carbon\Carbon::parse($asOfDate)->startOfMonth()->toDateString();
        $currMonthDetail = $this->categoryBreakdown($asOfDate, $currMonthStart);
        $prevMonthDetail = $this->categoryBreakdown($previousMonthEnd, $prevMonthStart);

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
        $allAssetCoas = array_unique(array_merge(array_column($prev['assets'], 'kode'), array_column($curr['assets'], 'kode')));
        $prevAssetsByKode = array_column($prev['assets'], null, 'kode');
        $currAssetsByKode = array_column($curr['assets'], null, 'kode');

        $totalAssetsDebit = 0;
        $totalAssetsCredit = 0;

        foreach ($allAssetCoas as $kode) {
            $p = $prevAssetsByKode[$kode] ?? ['nama' => $currAssetsByKode[$kode]['nama'], 'amount' => 0];
            $c = $currAssetsByKode[$kode] ?? ['nama' => $prevAssetsByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalAssetsDebit += $debit;
            $totalAssetsCredit += $credit;

            $detail = $kode === '1-1350' ? $this->mergeStorePeriods($prevStokBreakdown, $currStokBreakdown) : [];

            // ponytail: omit 1-1350 from print assets when net balance is 0 and sub-detail is empty
            if ($kode === '1-1350' && (int) round($p['amount']) === 0 && (int) round($c['amount']) === 0 && empty($detail)) {
                continue;
            }

            $assets[] = [
                'kode' => $kode,
                'nama' => $c['nama'],
                'tipe' => $c['tipe'] ?? 'asset',
                'saldo_normal' => $c['saldo_normal'] ?? 'debit',
                'prev' => (int) round($p['amount']),
                'debit' => $debit,
                'credit' => $credit,
                'curr' => (int) round($c['amount']),
                'detail' => $detail,
            ];
        }
        
        // sort assets hierarchically
        $assets = $this->sortHierarchical($assets);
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

            $liabilitiesItems[] = [
                'kode' => $kode,
                'nama' => $c['nama'],
                'tipe' => 'liability',
                'saldo_normal' => $c['saldo_normal'] ?? 'kredit',
                'prev' => (int) round($p['amount']),
                'debit' => $debit,
                'credit' => $credit,
                'curr' => (int) round($c['amount']),
            ];
        }
        $liabilitiesItems = $this->sortHierarchical($liabilitiesItems);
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

            $isShuLalu = $kode === $shuLaluKode;
            $row = [
                'kode' => $kode,
                'nama' => $c['nama'],
                'tipe' => 'equity',
                'saldo_normal' => $c['saldo_normal'] ?? 'kredit',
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
        $equityItems = $this->sortHierarchical($equityItems);
        foreach ($equityItems as $item) $pasiva[] = $item;
        foreach ($shuLaluItems as $item) $pasiva[] = $item;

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

        // 3. SHU Tahun Berjalan (current fiscal year)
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
        $prevExpByKode = array_column($prevFy['expense'], null, 'kode');
        $currExpByKode = array_column($currFy['expense'], null, 'kode');

        $saleRevKode = $this->getSaleRevenueCoaKode();
        $cogsKode = $this->getSaleCogsCoaKode();
        $expAccountKode = $this->getExpenseAccountCoaKode();

        $cogsPrev = (int) round($prevExpByKode[$cogsKode]['amount'] ?? 0);
        $cogsCurr = (int) round($currExpByKode[$cogsKode]['amount'] ?? 0);

        foreach ($allRevCoas as $kode) {
            $p = $prevRevByKode[$kode] ?? ['nama' => $currRevByKode[$kode]['nama'], 'amount' => 0];
            $c = $currRevByKode[$kode] ?? ['nama' => $prevRevByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);

            $detail = ($kode === $saleRevKode)
                ? $this->mergeProfitDetailPeriods($prevDetail, $currDetail)
                : [];

            // In Laba Rugi display: sale revenue account reflects gross profit (revenue - COGS)
            $isSaleRevenue = ($kode === $saleRevKode);
            $revPrev = $isSaleRevenue ? ((int) round($p['amount']) - $cogsPrev) : (int) round($p['amount']);
            $revCurr = $isSaleRevenue ? ((int) round($c['amount']) - $cogsCurr) : (int) round($c['amount']);

            $totalRevenueDebit += ($isSaleRevenue ? 0 : $debit);
            $totalRevenueCredit += ($isSaleRevenue ? ($revCurr - $revPrev) : $credit);

            $revenue[] = [
                'kode' => $kode,
                'nama' => $isSaleRevenue ? 'Pendapatan Penjualan (Profit)' : $c['nama'],
                'tipe' => 'revenue',
                'saldo_normal' => $c['saldo_normal'] ?? 'kredit',
                'prev' => $revPrev,
                'debit' => $isSaleRevenue ? 0 : $debit,
                'credit' => $isSaleRevenue ? ($revCurr - $revPrev) : $credit,
                'curr' => $revCurr,
                'detail' => $detail,
            ];
        }
        $revenue = $this->sortHierarchical($revenue);

        $expense = [];
        $totalExpenseDebit = 0;
        $totalExpenseCredit = 0;
        $allExpCoas = array_unique(array_merge(array_column($prevFy['expense'], 'kode'), array_column($currFy['expense'], 'kode')));
        foreach ($allExpCoas as $kode) {
            // Exclude COGS from Laba Rugi display because it is net-off against sale revenue profit
            if ($kode === $cogsKode) {
                continue;
            }

            $p = $prevExpByKode[$kode] ?? ['nama' => $currExpByKode[$kode]['nama'], 'amount' => 0];
            $c = $currExpByKode[$kode] ?? ['nama' => $prevExpByKode[$kode]['nama'], 'amount' => 0];
            $m = $monthRowsByKode[$kode] ?? ['debit' => 0, 'credit' => 0];

            $debit = (int) round($m['debit']);
            $credit = (int) round($m['credit']);
            $totalExpenseDebit += $debit;
            $totalExpenseCredit += $credit;

            $detail = match($kode) {
                $expAccountKode => $this->mergeDetailPeriods($this->filterExpenseDetail($prevDetail['expense']), $this->filterExpenseDetail($currDetail['expense'])),
                default => [],
            };
            $expense[] = [
                'kode' => $kode,
                'nama' => $c['nama'],
                'tipe' => 'expense',
                'saldo_normal' => $c['saldo_normal'] ?? 'debit',
                'prev' => (int) round($p['amount']),
                'debit' => $debit,
                'credit' => $credit,
                'curr' => (int) round($c['amount']),
                'detail' => $detail,
            ];
        }
        $expense = $this->sortHierarchical($expense);

        $omsetComparison = $this->buildOmsetComparison($prevMonthDetail, $currMonthDetail);

        $storeName = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Mitrasova POS');

        return [
            'store_name' => $storeName,
            'as_of_date' => \Carbon\Carbon::parse($asOfDate)->translatedFormat('d F Y'),
            'prev_date' => \Carbon\Carbon::parse($previousMonthEnd)->format('d/m/Y'),
            'curr_date' => \Carbon\Carbon::parse($asOfDate)->format('d/m/Y'),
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
                'prev' => (int) round($prevFy['total_revenue'] - $cogsPrev),
                'debit' => $totalRevenueDebit,
                'credit' => $totalRevenueCredit,
                'curr' => (int) round($currFy['total_revenue'] - $cogsCurr),
            ],
            'expense' => $expense,
            'total_expense' => [
                'prev' => (int) round($prevFy['total_expense'] - $cogsPrev),
                'debit' => $totalExpenseDebit,
                'credit' => $totalExpenseCredit,
                'curr' => (int) round($currFy['total_expense'] - $cogsCurr),
            ],
            'omset_comparison' => $omsetComparison,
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
            $roundedAmount = (int) round($amount);
            
            $item = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'saldo_normal' => $coa->saldo_normal,
                'amount' => $roundedAmount,
            ];

            if ($coa->tipe === 'asset') {
                $assets[] = $item;
                $totalAssets += ($coa->saldo_normal === 'debit' ? $roundedAmount : -$roundedAmount);
            } elseif ($coa->tipe === 'liability') {
                $liabilities[] = $item;
                $totalLiabilities += ($coa->saldo_normal === 'kredit' ? $roundedAmount : -$roundedAmount);
            } elseif ($coa->tipe === 'equity') {
                $equity[] = $item;
                $totalEquity += ($coa->saldo_normal === 'kredit' ? $roundedAmount : -$roundedAmount);
            } elseif ($coa->tipe === 'revenue') {
                $revenue[] = $item;
                $totalRevenue += ($coa->saldo_normal === 'kredit' ? $roundedAmount : -$roundedAmount);
            } elseif ($coa->tipe === 'expense') {
                $expense[] = $item;
                $totalExpense += ($coa->saldo_normal === 'debit' ? $roundedAmount : -$roundedAmount);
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
        $yearExpr = fn (string $col) => DB::getDriverName() === 'pgsql'
            ? "EXTRACT(YEAR FROM {$col})::int"
            : "CAST(STRFTIME('%Y', {$col}) AS INTEGER)";

        $gl = GeneralLedger::join('transaction_coa_mappings as tcm', 'tcm.uid', '=', 'general_ledger.transaction_coa_mapping_uid', 'left')
            ->join('chart_of_accounts as coa', DB::raw('coa.uid'), '=', DB::raw('COALESCE(tcm.chart_of_account_uid, general_ledger.chart_of_account_uid)'))
            ->whereIn('coa.tipe', ['revenue', 'expense'])
            ->whereYear('general_ledger.transaction_date', '<', $fyYear)
            ->groupBy(DB::raw($yearExpr('general_ledger.transaction_date')), 'coa.tipe')
            ->select(
                DB::raw($yearExpr('general_ledger.transaction_date') . ' as tahun'),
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
            ->groupBy(DB::raw($yearExpr('manual_journals.transaction_date')), 'coa.tipe')
            ->select(
                DB::raw($yearExpr('manual_journals.transaction_date') . ' as tahun'),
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
        $kategori = "CASE WHEN categories.uid IS NULL THEN 'Lain Lain' ELSE COALESCE(" . (DB::getDriverName() === 'pgsql' ? "initcap(parent_categories.nama)" : "parent_categories.nama") . ", 'Lain Lain') END";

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

        $expNamaExpr = DB::getDriverName() === 'pgsql' ? 'initcap(expense_categories.nama)' : 'expense_categories.nama';

        $expense = Expense::join('expense_categories', 'expenses.expense_category_uid', '=', 'expense_categories.uid')
            ->leftJoin('chart_of_accounts as exp_coa', 'exp_coa.uid', '=', 'expense_categories.chart_of_account_uid')
            ->where('expenses.status', '!=', 'void')
            ->whereDate('expenses.tanggal', '<=', $asOfDate)
            ->when($fromDate, fn($q) => $q->whereDate('expenses.tanggal', '>=', $fromDate))
            ->groupBy('expense_categories.uid', DB::raw($expNamaExpr), 'exp_coa.kode')
            ->select(DB::raw("$expNamaExpr as kategori"), DB::raw('exp_coa.kode as coa_kode'), DB::raw('SUM(expenses.amount) as amount'))
            ->get();

        return [
            'revenue' => $revenue,
            'cogs' => $cogs,
            'expense' => $expense,
        ];
    }

    private function mergeProfitDetailPeriods(array $prevDetail, array $currDetail): array
    {
        $prevRevMap = $prevDetail['revenue']->keyBy('kategori');
        $currRevMap = $currDetail['revenue']->keyBy('kategori');
        $prevCogsMap = $prevDetail['cogs']->keyBy('kategori');
        $currCogsMap = $currDetail['cogs']->keyBy('kategori');

        $allCategories = $prevDetail['revenue']->pluck('kategori')
            ->merge($currDetail['revenue']->pluck('kategori'))
            ->merge($prevDetail['cogs']->pluck('kategori'))
            ->merge($currDetail['cogs']->pluck('kategori'))
            ->unique();

        $result = [];
        foreach ($allCategories as $cat) {
            $pRev = (float) ($prevRevMap[$cat]->amount ?? 0);
            $cRev = (float) ($currRevMap[$cat]->amount ?? 0);
            $pCogs = (float) ($prevCogsMap[$cat]->amount ?? 0);
            $cCogs = (float) ($currCogsMap[$cat]->amount ?? 0);

            $pProfit = $pRev - $pCogs;
            $cProfit = $cRev - $cCogs;

            $result[] = [
                'kategori' => $cat,
                'prev' => (int) round($pProfit),
                'curr' => (int) round($cProfit),
            ];
        }

        usort($result, function($a, $b) {
            if ($a['kategori'] === 'Lain Lain') return 1;
            if ($b['kategori'] === 'Lain Lain') return -1;
            if ($b['curr'] !== $a['curr']) {
                return $b['curr'] <=> $a['curr'];
            }
            return strcmp($a['kategori'], $b['kategori']);
        });

        return $result;
    }

    private function buildOmsetComparison(array $prevDetail, array $currDetail): array
    {
        $prevRevMap = $prevDetail['revenue']->keyBy('kategori');
        $currRevMap = $currDetail['revenue']->keyBy('kategori');
        $prevCogsMap = $prevDetail['cogs']->keyBy('kategori');
        $currCogsMap = $currDetail['cogs']->keyBy('kategori');

        $allCategories = $prevDetail['revenue']->pluck('kategori')
            ->merge($currDetail['revenue']->pluck('kategori'))
            ->merge($prevDetail['cogs']->pluck('kategori'))
            ->merge($currDetail['cogs']->pluck('kategori'))
            ->unique();

        $rows = [];
        $totalPrevOmset = 0; $totalPrevHpp = 0; $totalPrevProfit = 0;
        $totalCurrOmset = 0; $totalCurrHpp = 0; $totalCurrProfit = 0;

        foreach ($allCategories as $cat) {
            $pOmset = (int) round($prevRevMap[$cat]->amount ?? 0);
            $cOmset = (int) round($currRevMap[$cat]->amount ?? 0);
            $pHpp = (int) round($prevCogsMap[$cat]->amount ?? 0);
            $cHpp = (int) round($currCogsMap[$cat]->amount ?? 0);

            $pProfit = $pOmset - $pHpp;
            $cProfit = $cOmset - $cHpp;

            $pMargin = $pOmset > 0 ? round(($pProfit / $pOmset) * 100, 1) : 0.0;
            $cMargin = $cOmset > 0 ? round(($cProfit / $cOmset) * 100, 1) : 0.0;

            $totalPrevOmset += $pOmset; $totalPrevHpp += $pHpp; $totalPrevProfit += $pProfit;
            $totalCurrOmset += $cOmset; $totalCurrHpp += $cHpp; $totalCurrProfit += $cProfit;

            $rows[] = [
                'kategori' => $cat,
                'prev_omset' => $pOmset,
                'prev_hpp' => $pHpp,
                'prev_profit' => $pProfit,
                'prev_margin' => $pMargin,
                'curr_omset' => $cOmset,
                'curr_hpp' => $cHpp,
                'curr_profit' => $cProfit,
                'curr_margin' => $cMargin,
            ];
        }

        usort($rows, function($a, $b) {
            if ($a['kategori'] === 'Lain Lain') return 1;
            if ($b['kategori'] === 'Lain Lain') return -1;
            if ($b['curr_omset'] !== $a['curr_omset']) {
                return $b['curr_omset'] <=> $a['curr_omset'];
            }
            return strcmp($a['kategori'], $b['kategori']);
        });

        $totalPrevMargin = $totalPrevOmset > 0 ? round(($totalPrevProfit / $totalPrevOmset) * 100, 1) : 0.0;
        $totalCurrMargin = $totalCurrOmset > 0 ? round(($totalCurrProfit / $totalCurrOmset) * 100, 1) : 0.0;

        return [
            'rows' => $rows,
            'totals' => [
                'prev_omset' => $totalPrevOmset,
                'prev_hpp' => $totalPrevHpp,
                'prev_profit' => $totalPrevProfit,
                'prev_margin' => $totalPrevMargin,
                'curr_omset' => $totalCurrOmset,
                'curr_hpp' => $totalCurrHpp,
                'curr_profit' => $totalCurrProfit,
                'curr_margin' => $totalCurrMargin,
            ],
        ];
    }

    private function sortHierarchical(array $items): array
    {
        // Filter out Level 1 header accounts (e.g. 1-0000, 2-0000, 3-0000, 4-0000, 5-0000)
        $items = array_values(array_filter($items, fn($item) => !preg_match('/^[1-5]-0000$/', $item['kode'] ?? '')));

        $allCoas = ChartOfAccount::select('uid', 'kode', 'parent_uid')->get();
        $coaByUid = $allCoas->keyBy('uid');

        // Identify parent-child relationships
        $parentKodeMap = [];
        $childrenMap = [];
        foreach ($allCoas as $c) {
            $parent = $c->parent_uid ? ($coaByUid[$c->parent_uid] ?? null) : null;
            $pKode = $parent ? $parent->kode : null;
            $parentKodeMap[$c->kode] = $pKode;
            if ($pKode && !preg_match('/^[1-5]-0000$/', $pKode)) {
                $childrenMap[$pKode][] = $c->kode;
            }
        }

        // Calculate level for each item
        $calculateLevel = function(string $kode) use ($parentKodeMap): int {
            $level = 2;
            $curr = $parentKodeMap[$kode] ?? null;
            while ($curr && !preg_match('/^[1-5]-0000$/', $curr)) {
                $level++;
                $curr = $parentKodeMap[$curr] ?? null;
            }
            return $level;
        };

        // Attach level and is_parent flag
        foreach ($items as &$item) {
            $k = $item['kode'] ?? '';
            $item['level'] = !empty($k) ? $calculateLevel($k) : 2;
            $item['is_parent'] = !empty($k) && !empty($childrenMap[$k]);
            $item['parent_kode'] = !empty($k) ? ($parentKodeMap[$k] ?? null) : null;
        }
        unset($item);

        // Map items by kode (after level & is_parent attached)
        $itemsByKode = [];
        foreach ($items as $item) {
            $itemsByKode[$item['kode']] = $item;
        }

        // Build tree order (Depth-First Search)
        $rootKodes = [];
        foreach ($items as $item) {
            $k = $item['kode'] ?? '';
            $p = !empty($k) ? ($parentKodeMap[$k] ?? null) : null;
            if (!$p || preg_match('/^[1-5]-0000$/', $p) || !isset($itemsByKode[$p])) {
                $rootKodes[] = $k;
            }
        }
        usort($rootKodes, fn($a, $b) => strcmp($a, $b));

        $ordered = [];
        $visited = [];
        $traverse = function(string $kode) use (&$traverse, &$ordered, &$visited, &$itemsByKode, &$childrenMap) {
            if (isset($visited[$kode])) return;
            $visited[$kode] = true;
            if (isset($itemsByKode[$kode])) {
                $ordered[] = $itemsByKode[$kode];
            }
            if (!empty($childrenMap[$kode])) {
                $childKodes = $childrenMap[$kode];
                usort($childKodes, fn($a, $b) => strcmp($a, $b));
                foreach ($childKodes as $ck) {
                    $traverse($ck);
                }
            }
        };

        foreach ($rootKodes as $rk) {
            $prevCount = count($ordered);
            $traverse($rk);
            $newCount = count($ordered);
            if ($newCount > $prevCount) {
                $ordered[$newCount - 1]['is_last_in_group'] = true;
            }
        }

        // Append any items that were not visited (fallback)
        foreach ($items as $item) {
            $k = $item['kode'] ?? '';
            if (!isset($visited[$k])) {
                $ordered[] = $item;
            }
        }

        return $ordered;
    }

    private function buildTree(array $items): array
    {
        // Filter out Level 1 header accounts (e.g. 1-0000, 2-0000, 3-0000, 4-0000, 5-0000)
        $items = array_values(array_filter($items, fn($item) => !preg_match('/^[1-5]-0000$/', $item['kode'] ?? '')));

        $allCoas = ChartOfAccount::select('uid', 'kode', 'parent_uid')->get();
        $coaByUid = $allCoas->keyBy('uid');

        // Identify parent-child relationships
        $parentKodeMap = [];
        $childrenMap = [];
        foreach ($allCoas as $c) {
            $parent = $c->parent_uid ? ($coaByUid[$c->parent_uid] ?? null) : null;
            $pKode = $parent ? $parent->kode : null;
            $parentKodeMap[$c->kode] = $pKode;
            if ($pKode && !preg_match('/^[1-5]-0000$/', $pKode)) {
                $childrenMap[$pKode][] = $c->kode;
            }
        }

        // Calculate level for each item
        $calculateLevel = function(string $kode) use ($parentKodeMap): int {
            $level = 2;
            $curr = $parentKodeMap[$kode] ?? null;
            while ($curr && !preg_match('/^[1-5]-0000$/', $curr)) {
                $level++;
                $curr = $parentKodeMap[$curr] ?? null;
            }
            return $level;
        };

        // Attach level, is_parent flag, parent_kode, and empty children array
        $itemsByKode = [];
        foreach ($items as $item) {
            $k = (string) ($item['kode'] ?? '');
            $item['level'] = !empty($k) ? $calculateLevel($k) : 2;
            $item['is_parent'] = !empty($k) && !empty($childrenMap[$k]);
            $item['parent_kode'] = !empty($k) ? ($parentKodeMap[$k] ?? null) : null;
            $item['children'] = [];
            $itemsByKode[$k] = $item;
        }

        // Build nested tree structure
        $childKodes = [];
        foreach ($itemsByKode as $kode => $item) {
            $p = $item['parent_kode'];
            if ($p && !preg_match('/^[1-5]-0000$/', $p) && isset($itemsByKode[$p])) {
                $itemsByKode[$p]['children'][] = &$itemsByKode[$kode];
                $childKodes[$kode] = true;
            }
        }

        $tree = [];
        foreach ($itemsByKode as $kode => $item) {
            if (!isset($childKodes[$kode])) {
                $tree[] = $item;
            }
        }

        $sortChildren = function(&$node) use (&$sortChildren) {
            if (!empty($node['children'])) {
                usort($node['children'], fn($a, $b) => strcmp($a['kode'] ?? '', $b['kode'] ?? ''));
                foreach ($node['children'] as &$child) {
                    $sortChildren($child);
                }
                unset($child);
            }
        };

        usort($tree, fn($a, $b) => strcmp($a['kode'] ?? '', $b['kode'] ?? ''));
        foreach ($tree as &$rootNode) {
            $sortChildren($rootNode);
        }
        unset($rootNode);

        return $tree;
    }

    private function mergeDetailPeriods($prevRows, $currRows): array
    {
        $prevMap = $prevRows->keyBy('kategori');
        $currMap = $currRows->keyBy('kategori');
        $allCategories = $prevRows->pluck('kategori')->merge($currRows->pluck('kategori'))->unique();

        $result = [];
        foreach ($allCategories as $cat) {
            // ponytail: show every category even when 0 (renders as "-"); user wants
            // the full CoA list in the print, not just active buckets.
            $result[] = [
                'kategori' => $cat,
                'prev' => (int) round($prevMap[$cat]->amount ?? 0),
                'curr' => (int) round($currMap[$cat]->amount ?? 0),
            ];
        }

        usort($result, function($a, $b) {
            if ($a['kategori'] === 'Lain Lain') return 1;
            if ($b['kategori'] === 'Lain Lain') return -1;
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
        $intransitMappingUids = TransactionCoaMapping::withoutGlobalScopes()->where('slot', 'movement_intransit')->pluck('uid');
        $intransitCoaUids = ChartOfAccount::withoutGlobalScopes()->where('kode', '1-1350')->pluck('uid');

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
            ->where(function($q) use ($intransitMappingUids, $intransitCoaUids) {
                $q->whereIn('general_ledger.transaction_coa_mapping_uid', $intransitMappingUids)
                  ->orWhereIn('general_ledger.chart_of_account_uid', $intransitCoaUids);
            })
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
            $amt = (int) round($row->amount);
            if ($amt === 0) continue;
            $result[] = [
                'kategori' => $row->kategori,
                'debit' => $normalBalance === 'debit' ? $amt : 0,
                'credit' => $normalBalance === 'credit' ? $amt : 0,
                'amount' => $amt,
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
                $totalRevenue += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'expense') {
                $totalExpense += ($coaSaldoNormal === 'debit' ? $r['amount'] : -$r['amount']);
            }
        }

        $saleRevKode = $this->getSaleRevenueCoaKode();
        $cogsKode = $this->getSaleCogsCoaKode();
        $expAccountKode = $this->getExpenseAccountCoaKode();

        foreach ($fyRows as $r) {
            $coaSaldoNormal = $r['saldo_normal'] ?? 'debit';
            if ($r['tipe'] === 'revenue') {
                $r['detail'] = $r['kode'] === $saleRevKode
                    ? $this->formatApiDetail($fyDetail['revenue'], 'credit')
                    : [];
                $revenue[] = $r;
                $fyTotalRevenue += ($coaSaldoNormal === 'kredit' ? $r['amount'] : -$r['amount']);
            } elseif ($r['tipe'] === 'expense') {
                $r['detail'] = match($r['kode']) {
                    $expAccountKode => $this->formatApiDetail($this->filterExpenseDetail($fyDetail['expense']), 'debit'),
                    $cogsKode => $this->formatApiDetail($fyDetail['cogs'], 'debit'),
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

        $assets = $this->buildTree($assets);
        $liabilities = $this->buildTree($liabilities);
        $equity = $this->buildTree($equity);
        $revenue = $this->buildTree($revenue);
        $expense = $this->buildTree($expense);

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
                    'total_revenue' => (int) round($fyTotalRevenue),
                ],
                'expense' => [
                    'items' => $expense,
                    'total_expense' => (int) round($fyTotalExpense),
                ],
                'shu' => [
                    'total' => (int) round($shuLaluActual + $shuBerjalan),
                    'berjalan' => (int) round($shuBerjalan),
                    'lalu' => (int) round($shuLaluActual),
                    'lalu_label' => "Tahun " . ($fyYear - 1) . " & sebelumnya",
                    'lalu_detail' => $this->computeShuByYear($endDate),
                ],
                'is_balanced' => abs($totalAssetsAndExpenses - $totalLiabilitiesAndEquity) < 1,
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

            // ponytail: round monetary amounts to integer (Rupiah standard) so fractional backfill/tax numbers do not prevent exact zero-balance reconciliation
            $rawAmount = $coa->saldo_normal === 'debit' ? $d - $c : $c - $d;
            $roundedAmount = (int) round($rawAmount);

            $rows[$coa->uid] = [
                'kode' => $coa->kode,
                'nama' => $coa->nama,
                'tipe' => $coa->tipe,
                'saldo_normal' => $coa->saldo_normal,
                'debit' => (int) round($d),
                'credit' => (int) round($c),
                'amount' => $roundedAmount,
            ];
        }

        return $rows;
    }
}
