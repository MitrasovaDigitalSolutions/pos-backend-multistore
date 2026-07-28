@extends('layouts.print-report')
@section('title', 'Laporan Neraca')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '(' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.') . ($amount < 0 ? ')' : '');
    $formatNum = static fn ($amount) => $amount == 0 ? '-' : $formatCurrency($amount);

    // ponytail: extract detail arrays for separate detail pages
    $revenueDetail = [];
    $expenseOperationalDetail = [];
    $hppDetail = [];
    foreach ($revenue as $row) {
        if ($row['kode'] === '4-1000' && !empty($row['detail'])) {
            $revenueDetail = $row['detail'];
            break;
        }
    }
    foreach ($expense as $row) {
        if ($row['kode'] === '5-1000' && !empty($row['detail'])) {
            $expenseOperationalDetail = $row['detail'];
        }
        if ($row['kode'] === '5-1800' && !empty($row['detail'])) {
            $hppDetail = $row['detail'];
        }
    }

    // ponytail: 2-column layout — split detail in half
    $halfRev = (int) ceil(count($revenueDetail) / 2);
    $totalPrevRev = array_sum(array_column($revenueDetail, 'prev'));
    $totalCurrRev = array_sum(array_column($revenueDetail, 'curr'));

    $halfExp = (int) ceil(count($expenseOperationalDetail) / 2);
    $totalPrevExp = array_sum(array_column($expenseOperationalDetail, 'prev'));
    $totalCurrExp = array_sum(array_column($expenseOperationalDetail, 'curr'));

    $halfHpp = (int) ceil(count($hppDetail) / 2);
    $totalPrevHpp = array_sum(array_column($hppDetail, 'prev'));
    $totalCurrHpp = array_sum(array_column($hppDetail, 'curr'));

    $detailYear = \Carbon\Carbon::parse($as_of_date)->year;
@endphp

<style>
    /* ponytail: darker column-header background so they stand out from section-header rows */
    .report-table th {
        background-color: #0F6A4B !important;
        color: #ffffff !important;
    }
</style>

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

@if($orientation === 'landscape')
<table style="width:100%; border-collapse: collapse;">
    <tr>
        <td style="width:50%; vertical-align: top; padding-right: 8px;">
@endif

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
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
            </tr>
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
                <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['prev']) }}</td>
                <td class="text-right tabular-nums nowrap" style="{{ (!empty($row['is_shu']) || !empty($row['is_shu_lalu'])) ? 'font-weight: bold;' : '' }}">{{ $formatNum($row['curr']) }}</td>
            </tr>
        @endforeach
        <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
            <td colspan="2" class="text-right">JUMLAH PASIVA</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['curr']) }}</td>
        </tr>
    </tbody>
</table>

@if($orientation === 'landscape')
        </td>
        <td style="width:50%; vertical-align: top; padding-left: 8px;">
@endif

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
            <td colspan="4">PENDAPATAN</td>
        </tr>
        @foreach($revenue as $row)
            <tr>
                <td>{{ $row['kode'] }}</td>
                <td>{{ $row['nama'] }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
            </tr>
        @endforeach
        <tr class="total-row">
            <td colspan="2" class="text-right">JUMLAH PENDAPATAN</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['curr']) }}</td>
        </tr>

        <tr class="total-row">
            <td colspan="4">BIAYA-BIAYA</td>
        </tr>
        @foreach($expense as $row)
            <tr>
                <td>{{ $row['kode'] }}</td>
                <td>{{ $row['nama'] }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($row['curr']) }}</td>
            </tr>
        @endforeach
        <tr class="total-row">
            <td colspan="2" class="text-right">JUMLAH BIAYA-BIAYA</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['curr']) }}</td>
        </tr>

        <tr class="total-row" style="border-bottom: 3px double #059669 !important;">
            <td colspan="2" class="text-right">S.H.U TAHUN BERJALAN</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['prev']) }}</td>
            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['curr']) }}</td>
        </tr>
    </tbody>
</table>

@if($orientation === 'landscape')
        </td>
    </tr>
</table>
@endif

{{-- ===== DETAIL PAGES ===== --}}

@if($detail_revenue && !empty($revenueDetail))
<div style="page-break-before: always;">
    <h2 style="text-align:center; margin-bottom:12px; font-size:14px; font-weight:800; color:#059669; text-transform:uppercase; letter-spacing:-0.025em;">DETAIL PENDAPATAN PENJUALAN<br>TAHUN {{ $detailYear }}</h2>
    <table style="width:100%; border-collapse: collapse;">
        <tr>
            <td style="width:50%; vertical-align: top; padding-right: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($revenueDetail, 0, $halfRev) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
            <td style="width:50%; vertical-align: top; padding-left: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($revenueDetail, $halfRev) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
    <table class="report-table" style="width:100%; margin-top:2px;">
        <tbody>
            <tr class="total-row" style="border-top: 2px solid #059669;">
                <td style="width:50%;"></td>
                <td style="width:20%;" class="text-right">TOTAL</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalPrevRev) }}</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalCurrRev) }}</td>
            </tr>
        </tbody>
    </table>
</div>
@endif

@if($detail_expense && !empty($expenseOperationalDetail))
<div style="page-break-before: always;">
    <h2 style="text-align:center; margin-bottom:12px; font-size:14px; font-weight:800; color:#059669; text-transform:uppercase; letter-spacing:-0.025em;">DETAIL BEBAN OPERASIONAL<br>TAHUN {{ $detailYear }}</h2>
    <table style="width:100%; border-collapse: collapse;">
        <tr>
            <td style="width:50%; vertical-align: top; padding-right: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($expenseOperationalDetail, 0, $halfExp) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
            <td style="width:50%; vertical-align: top; padding-left: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($expenseOperationalDetail, $halfExp) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
    <table class="report-table" style="width:100%; margin-top:2px;">
        <tbody>
            <tr class="total-row" style="border-top: 2px solid #059669;">
                <td style="width:50%;"></td>
                <td style="width:20%;" class="text-right">TOTAL</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalPrevExp) }}</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalCurrExp) }}</td>
            </tr>
        </tbody>
    </table>
</div>
@endif

@if($detail_hpp && !empty($hppDetail))
<div style="page-break-before: always;">
    <h2 style="text-align:center; margin-bottom:12px; font-size:14px; font-weight:800; color:#059669; text-transform:uppercase; letter-spacing:-0.025em;">DETAIL BEBAN PEMBELIAN<br>TAHUN {{ $detailYear }}</h2>
    <table style="width:100%; border-collapse: collapse;">
        <tr>
            <td style="width:50%; vertical-align: top; padding-right: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($hppDetail, 0, $halfHpp) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
            <td style="width:50%; vertical-align: top; padding-left: 6px;">
                <table class="report-table report-table-striped" style="width:100%;">
                    <thead>
                        <tr>
                            <th width="55%">KATEGORI</th>
                            <th width="22%" class="text-right">{{ $prev_label }}</th>
                            <th width="23%" class="text-right">{{ $curr_label }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(array_slice($hppDetail, $halfHpp) as $d)
                        <tr>
                            <td>{{ $d['kategori'] }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($d['curr']) }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
    <table class="report-table" style="width:100%; margin-top:2px;">
        <tbody>
            <tr class="total-row" style="border-top: 2px solid #059669;">
                <td style="width:50%;"></td>
                <td style="width:20%;" class="text-right">TOTAL</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalPrevHpp) }}</td>
                <td style="width:15%;" class="text-right tabular-nums nowrap">{{ $formatNum($totalCurrHpp) }}</td>
            </tr>
        </tbody>
    </table>
</div>
@endif

@endsection
