@extends('layouts.print-report')
@section('title', 'Laporan Laba Rugi')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));

    $salesData = collect($reportData)->where('tipe', 'sale')->values();
    $expensesData = collect($reportData)->where('tipe', 'expense')->values();
@endphp

<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $storeName }}</h2>
            @if($storeAddress)
                <div class="company-address">{{ $storeAddress }}</div>
            @endif
            @if($storePhone)
                <div class="company-address">Telp: {{ $storePhone }}</div>
            @endif
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">LAPORAN LABA RUGI</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Periode:</span> {{ $from->format('d/m/Y') }} s/d {{ $to->format('d/m/Y') }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<h3 class="section-title" style="font-size: 10px; font-weight: bold; color: #064e3b; margin-top: 15px; margin-bottom: 5px; text-transform: uppercase;">I. Rincian Pendapatan (Penjualan Barang)</h3>
<table class="report-table report-table-striped" style="margin-top: 5px;">
    <thead>
        <tr>
            <th style="width: 4%" class="text-center">No</th>
            <th style="width: 14%" class="nowrap">Tanggal</th>
            <th style="width: 18%" class="nowrap">No. Faktur</th>
            <th>Keterangan</th>
            <th style="width: 14%" class="text-right">H. Jual</th>
            <th style="width: 14%" class="text-right">HPP (COGS)</th>
            <th style="width: 12%" class="text-right">Diskon</th>
            <th style="width: 14%" class="text-right">Laba Penjualan</th>
        </tr>
    </thead>
    <tbody>
        @forelse($salesData as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row['tanggal'] }}</td>
                <td class="nowrap">{{ $row['no_faktur'] }}</td>
                <td class="nowrap">{{ $row['keterangan'] }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row['h_jual']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row['hpp']) }}</td>
                <td class="text-right tabular-nums">{{ $row['diskon'] > 0 ? $formatCurrency($row['diskon']) : '-' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row['laba_rugi']) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="8" class="text-center" style="padding: 15px 0; color: #64748b;">Tidak ada data penjualan pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="4" class="text-right">SUBTOTAL PENDAPATAN</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalHJual) }}</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($salesData->sum('hpp')) }}</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalDiskon) }}</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($salesData->sum('laba_rugi')) }}</td>
        </tr>
    </tbody>
</table>

<h3 class="section-title" style="font-size: 10px; font-weight: bold; color: #064e3b; margin-top: 20px; margin-bottom: 5px; text-transform: uppercase;">II. Rincian Pengeluaran (Beban Operasional)</h3>
<table class="report-table report-table-striped" style="margin-top: 5px; page-break-inside: avoid;">
    <thead>
        <tr>
            <th style="width: 4%" class="text-center">No</th>
            <th style="width: 14%" class="nowrap">Tanggal</th>
            <th style="width: 18%" class="nowrap">No. Transaksi</th>
            <th>Keterangan / Deskripsi</th>
            <th style="width: 18%" class="text-right">Jumlah Pengeluaran</th>
        </tr>
    </thead>
    <tbody>
        @forelse($expensesData as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row['tanggal'] }}</td>
                <td class="nowrap">{{ $row['no_faktur'] }}</td>
                <td class="nowrap">{{ $row['keterangan'] }}</td>
                <td class="text-right tabular-nums text-red">{{ $formatCurrency(abs($row['hpp'])) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="5" class="text-center" style="padding: 15px 0; color: #64748b;">Tidak ada data pengeluaran pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="4" class="text-right">SUBTOTAL PENGELUARAN</td>
            <td class="text-right tabular-nums text-red">{{ $formatCurrency($totalPengeluaran) }}</td>
        </tr>
    </tbody>
</table>

<div style="margin-top: 20px; float: right; width: 280px; font-size: 9px;">
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            <td style="padding: 4px 0; color: #475569;">Total Pendapatan (Penjualan Bersih)</td>
            <td style="padding: 4px 0; text-align: right; font-weight: bold; font-family: 'Courier New', monospace;">{{ $formatCurrency($totalPendapatan) }}</td>
        </tr>
        <tr>
            <td style="padding: 4px 0; color: #475569;">Total HPP (Harga Pokok Penjualan)</td>
            <td style="padding: 4px 0; text-align: right; font-family: 'Courier New', monospace;">{{ $formatCurrency($totalHJual - $totalDiskon - $totalLabaRugi - $totalPengeluaran) }}</td>
        </tr>
        <tr style="border-top: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0;">
            <td style="padding: 6px 0; color: #0f172a; font-weight: bold;">Laba Kotor (Gross Profit)</td>
            <td style="padding: 6px 0; text-align: right; font-weight: bold; color: #064e3b; font-family: 'Courier New', monospace;">{{ $formatCurrency($totalLabaRugi + $totalPengeluaran) }}</td>
        </tr>
        <tr>
            <td style="padding: 4px 0; color: #475569; padding-top: 8px;">Total Pengeluaran (Beban Operasional)</td>
            <td style="padding: 4px 0; text-align: right; color: #ef4444; font-family: 'Courier New', monospace; padding-top: 8px;">{{ $formatCurrency($totalPengeluaran) }}</td>
        </tr>
        <tr style="border-top: 1.5px solid #0f172a; font-size: 10px;">
            <td style="padding: 8px 0; color: #0f172a; font-weight: bold; text-transform: uppercase;">Laba / Rugi Bersih</td>
            <td style="padding: 8px 0; text-align: right; font-weight: bold; font-family: 'Courier New', monospace; color: {{ $totalLabaRugi < 0 ? '#ef4444' : '#064e3b' }}">{{ $formatCurrency($totalLabaRugi) }}</td>
        </tr>
    </table>
</div>
<div style="clear: both;"></div>
@endsection
