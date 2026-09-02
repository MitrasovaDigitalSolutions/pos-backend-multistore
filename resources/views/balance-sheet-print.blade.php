@extends('layouts.print-report')
@section('title', 'Laporan Neraca')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '(' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.') . ($amount < 0 ? ')' : '');
    $formatNum = static fn ($amount) => $amount == 0 ? '-' : $formatCurrency($amount);

    // ponytail: landscape lite — cap Beban Operasional sub-rows to keep report on 1 page.
    // Estimate usable height (pt) from paper, subtract header + base laba rugi rows,
    // reserve one row for the "Lainnya" aggregate. Constants are conservative.
    $paperHeightPt = ($paper_size ?? 'A4') === 'F4' ? 936 : 595;
    $capAvailablePt = $paperHeightPt - 85 - 62; // margins 30mm + report header
    $baseRowsPt = 5 * 17 + (count($revenue) + count($expense)) * 14;
    $landscapeCap = $orientation === 'landscape' ? max(0, floor(($capAvailablePt - $baseRowsPt - 17) / 14)) : PHP_INT_MAX;
@endphp

<style>
    /* ponytail: darker column-header background so they stand out from section-header rows */
    .report-table th {
        background-color: #0F6A4B !important;
        color: #ffffff !important;
    }
</style>

@if($orientation === 'portrait')

<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $store_name }}</h2>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">NERACA</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Per:</span> {{ $as_of_date }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<table class="report-table report-table-striped" style="margin-top: 5px;">
    <thead>
        <tr>
            <th style="width:15%">KODE</th>
            <th style="width:45%">NAMA REKENING</th>
            <th style="width:20%" class="text-right">{{ $prev_label }}</th>
            <th style="width:20%" class="text-right">{{ $curr_label }}</th>
        </tr>
    </thead>
    <tbody>
        <tr class="total-row">
            <td colspan="4">AKTIVA</td>
        </tr>
        @foreach($assets as $row)
            <tr>
                <td>{{ $row['kode'] }}</td>
                <td>{{ $row['nama'] }}</td>
                @if(!empty($row['detail']))
                    <td></td>
                    <td></td>
                @else
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
                @endif
            </tr>
            @if(!empty($row['detail']))
                @foreach($row['detail'] as $d)
                <tr>
                    <td></td>
                    <td style="padding-left:20px;">{{ $d['store_name'] }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                </tr>
                @endforeach
            @endif
        @endforeach
        <tr class="total-row">
            <td colspan="2" class="text-right">JUMLAH AKTIVA</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['curr']) }}</td>
        </tr>

        <tr class="total-row">
            <td colspan="4">PASIVA</td>
        </tr>
        @foreach($pasiva as $row)
            <tr>
                <td>{{ $row['kode'] }}</td>
                <td style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $row['nama'] }}</td>
                @if($orientation === 'portrait' && !empty($row['is_shu_lalu']) && !empty($shu_lalu_detail))
                    <td></td>
                    <td></td>
                @else
                    <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['prev']) }}</td>
                    <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['curr']) }}</td>
                @endif
            </tr>
            @if($orientation === 'portrait' && !empty($row['is_shu_lalu']) && !empty($shu_lalu_detail))
                @foreach($shu_lalu_detail as $y)
                <tr>
                    <td></td>
                    <td style="padding-left:20px;">Tahun {{ $y['tahun'] }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($y['prev']) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($y['curr']) }}</td>
                </tr>
                @endforeach
            @endif
        @endforeach
        <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
            <td colspan="2" class="text-right">JUMLAH PASIVA</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['curr']) }}</td>
        </tr>
    </tbody>
</table>

<div style="page-break-before: always;"></div>

<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $store_name }}</h2>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">LABA RUGI</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Per:</span> {{ $as_of_date }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

    <table class="report-table report-table-striped" style="margin-top: 5px;">
        <thead>
            <tr>
                <th style="width:12%">KODE</th>
                <th style="width:36%">NAMA REKENING</th>
                <th style="width:13%" class="text-right">{{ $prev_label }}</th>
                <th style="width:13%" class="text-right">DEBIT</th>
                <th style="width:13%" class="text-right">KREDIT</th>
                <th style="width:13%" class="text-right">{{ $curr_label }}</th>
            </tr>
        </thead>
        <tbody>
            <tr class="total-row">
                <td colspan="6">PENDAPATAN</td>
            </tr>
            @foreach($revenue as $row)
                <tr>
                    <td>{{ $row['kode'] }}</td>
                    <td>{{ $row['nama'] }}</td>
                    @if($orientation === 'portrait' && !empty($row['detail']))
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
                    @endif
                </tr>
                @if($orientation === 'portrait' && !empty($row['detail']))
                    @foreach($row['detail'] as $d)
                    <tr>
                        <td></td>
                        <td style="padding-left:20px;">Penjualan {{ $d['kategori'] }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">-</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr'] - $d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                    </tr>
                    @endforeach
                @endif
            @endforeach
            <tr class="total-row">
                <td colspan="2" class="text-right">JUMLAH PENDAPATAN</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['curr']) }}</td>
            </tr>

            <tr class="total-row">
                <td colspan="6">BIAYA-BIAYA</td>
            </tr>
            @foreach($expense as $row)
                @php
                    // ponytail: landscape lite shows sub-rows only for Beban Operasional
                    $showDetail = !empty($row['detail']) && ($orientation === 'portrait' || ($orientation === 'landscape' && $row['kode'] === '5-1000'));
                    $subRows = $showDetail ? array_slice($row['detail'], 0, $landscapeCap) : [];
                    $sisaRows = $showDetail ? array_slice($row['detail'], $landscapeCap) : [];
                    $sisaPrev = (int) array_sum(array_column($sisaRows, 'prev'));
                    $sisaCurr = (int) array_sum(array_column($sisaRows, 'curr'));
                @endphp
                <tr>
                    <td>{{ $row['kode'] }}</td>
                    <td>{{ $row['nama'] }}</td>
                    @if($showDetail)
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
                    @endif
                </tr>
                @if($showDetail)
                    @foreach($subRows as $d)
                    <tr>
                        <td></td>
                        <td style="padding-left:20px;">{{ $row['kode'] === '5-1800' ? 'Pembelian ' . $d['kategori'] : $d['kategori'] }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr'] - $d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">-</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                    </tr>
                    @endforeach
                    @if($sisaRows)
                    <tr>
                        <td></td>
                        <td style="padding-left:20px;">Lainnya (+{{ count($sisaRows) }} kategori)</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaPrev) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaCurr - $sisaPrev) }}</td>
                        <td class="text-right tabular-nums nowrap">-</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaCurr) }}</td>
                    </tr>
                    @endif
                @endif
            @endforeach
            <tr class="total-row">
                <td colspan="2" class="text-right">JUMLAH BIAYA-BIAYA</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['curr']) }}</td>
            </tr>

            <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
                <td colspan="2" class="text-right">S.H.U TAHUN BERJALAN</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['prev_berjalan']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['debit_berjalan'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['credit_berjalan'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['curr_berjalan']) }}</td>
            </tr>
        </tbody>
    </table>

@else

{{-- Landscape: 1 table per page, split into 2 sections side by side (left col fills first) --}}

<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $store_name }}</h2>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">NERACA</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Per:</span> {{ $as_of_date }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<table style="width:100%; border-collapse: collapse;">
    <tr>
        <td style="width:50%; vertical-align: top; padding-right: 8px;">
            <table class="report-table report-table-striped" style="margin-top: 5px;">
                <thead>
                    <tr>
                        <th style="width:12%">KODE</th>
                        <th style="width:36%">NAMA REKENING</th>
                        <th style="width:13%" class="text-right">{{ $prev_label }}</th>
                        <th style="width:13%" class="text-right">DEBIT</th>
                        <th style="width:13%" class="text-right">KREDIT</th>
                        <th style="width:13%" class="text-right">{{ $curr_label }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="total-row">
                        <td colspan="6">AKTIVA</td>
                    </tr>
            @foreach($assets as $row)
                @php
                    $isContra = ($row['saldo_normal'] ?? '') === 'kredit';
                @endphp
                <tr>
                    <td>{{ $row['kode'] }}</td>
                    <td>{{ $row['nama'] }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev'] == 0 ? 0 : ($isContra ? -$row['prev'] : $row['prev'])) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['debit'] ?? 0) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['credit'] ?? 0) }}</td>
                    <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr'] == 0 ? 0 : ($isContra ? -$row['curr'] : $row['curr'])) }}</td>
                </tr>
            @endforeach
                    <tr class="total-row">
                        <td colspan="2" class="text-right">JUMLAH AKTIVA</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['curr']) }}</td>
                    </tr>
                </tbody>
            </table>
        </td>
        <td style="width:50%; vertical-align: top; padding-left: 8px;">
            <table class="report-table report-table-striped" style="margin-top: 5px;">
                <thead>
                    <tr>
                        <th style="width:12%">KODE</th>
                        <th style="width:36%">NAMA REKENING</th>
                        <th style="width:13%" class="text-right">{{ $prev_label }}</th>
                        <th style="width:13%" class="text-right">DEBIT</th>
                        <th style="width:13%" class="text-right">KREDIT</th>
                        <th style="width:13%" class="text-right">{{ $curr_label }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="total-row">
                        <td colspan="6">PASIVA</td>
                    </tr>
                    @foreach($pasiva as $row)
                        <tr>
                            <td>{{ $row['kode'] }}</td>
                            <td style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $row['nama'] }}</td>
                            <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['curr']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
                        <td colspan="2" class="text-right">JUMLAH PASIVA</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['curr']) }}</td>
                    </tr>
                </tbody>
            </table>
        </td>
    </tr>
</table>

<div style="page-break-before: always;"></div>

<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $store_name }}</h2>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">LABA RUGI</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Per:</span> {{ $as_of_date }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<table style="width:100%; border-collapse: collapse;">
    <tr>
        <td style="width:50%; vertical-align: top; padding-right: 8px;">
            <table class="report-table report-table-striped" style="margin-top: 5px;">
                <thead>
                    <tr>
                        <th style="width:12%">KODE</th>
                        <th style="width:36%">NAMA REKENING</th>
                        <th style="width:13%" class="text-right">{{ $prev_label }}</th>
                        <th style="width:13%" class="text-right">DEBIT</th>
                        <th style="width:13%" class="text-right">KREDIT</th>
                        <th style="width:13%" class="text-right">{{ $curr_label }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="total-row">
                        <td colspan="6">PENDAPATAN</td>
                    </tr>
                    @foreach($revenue as $row)
                        <tr>
                            <td>{{ $row['kode'] }}</td>
                            <td>{{ $row['nama'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($row['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($row['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total-row">
                        <td colspan="2" class="text-right">JUMLAH PENDAPATAN</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['curr']) }}</td>
                    </tr>
                </tbody>
            </table>
        </td>
        <td style="width:50%; vertical-align: top; padding-left: 8px;">
            <table class="report-table report-table-striped" style="margin-top: 5px;">
                <thead>
                    <tr>
                        <th style="width:12%">KODE</th>
                        <th style="width:36%">NAMA REKENING</th>
                        <th style="width:13%" class="text-right">{{ $prev_label }}</th>
                        <th style="width:13%" class="text-right">DEBIT</th>
                        <th style="width:13%" class="text-right">KREDIT</th>
                        <th style="width:13%" class="text-right">{{ $curr_label }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="total-row">
                        <td colspan="6">BIAYA-BIAYA</td>
                    </tr>
                    @foreach($expense as $row)
                        @php
                            // ponytail: landscape lite shows sub-rows only for Beban Operasional
                            $showDetail = !empty($row['detail']) && ($orientation === 'portrait' || ($orientation === 'landscape' && $row['kode'] === '5-1000'));
                            $subRows = $showDetail ? array_slice($row['detail'], 0, $landscapeCap) : [];
                            $sisaRows = $showDetail ? array_slice($row['detail'], $landscapeCap) : [];
                            $sisaPrev = (int) array_sum(array_column($sisaRows, 'prev'));
                            $sisaCurr = (int) array_sum(array_column($sisaRows, 'curr'));
                        @endphp
                        <tr>
                            <td>{{ $row['kode'] }}</td>
                            <td>{{ $row['nama'] }}</td>
                            @if($showDetail)
                                <td></td>
                                <td></td>
                                <td></td>
                                <td></td>
                            @else
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['debit'] ?? 0) }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['credit'] ?? 0) }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
                            @endif
                        </tr>
                        @if($showDetail)
                            @foreach($subRows as $d)
                            <tr>
                                <td></td>
                                <td style="padding-left:20px;">{{ $row['kode'] === '5-1800' ? 'Pembelian ' . $d['kategori'] : $d['kategori'] }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr'] - $d['prev']) }}</td>
                                <td class="text-right tabular-nums nowrap">-</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                            </tr>
                            @endforeach
                            @if($sisaRows)
                            <tr>
                                <td></td>
                                <td style="padding-left:20px;">Lainnya (+{{ count($sisaRows) }} kategori)</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaPrev) }}</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaCurr - $sisaPrev) }}</td>
                                <td class="text-right tabular-nums nowrap">-</td>
                                <td class="text-right tabular-nums nowrap">{{ $formatNum($sisaCurr) }}</td>
                            </tr>
                            @endif
                        @endif
                    @endforeach
                    <tr class="total-row">
                        <td colspan="2" class="text-right">JUMLAH BIAYA-BIAYA</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['curr']) }}</td>
                    </tr>

                    <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
                        <td colspan="2" class="text-right">S.H.U TAHUN BERJALAN</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['prev_berjalan']) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['debit_berjalan'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['credit_berjalan'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['curr_berjalan']) }}</td>
                    </tr>
                </tbody>
            </table>
        </td>
    </tr>
</table>

@endif

@endsection
