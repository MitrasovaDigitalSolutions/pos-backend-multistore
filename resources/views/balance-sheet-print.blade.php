@extends('layouts.print-report')
@section('title', 'Laporan Neraca')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '(' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.') . ($amount < 0 ? ')' : '');
    $formatNum = static fn ($amount) => $amount == 0 ? '-' : $formatCurrency($amount);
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

@if($orientation === 'portrait')
    <div style="page-break-before: always;"></div>
@endif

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

@endsection
