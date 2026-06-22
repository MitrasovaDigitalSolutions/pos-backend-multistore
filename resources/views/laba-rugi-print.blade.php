@extends('layouts.print-report')
@section('title', 'Laporan Laba Rugi')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));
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

<table class="report-table report-table-striped">
    <thead>
        <tr>
            <th style="width: 4%" class="text-center">No</th>
            <th style="width: 12%" class="nowrap">Tanggal</th>
            <th style="width: 16%" class="nowrap">No. Faktur</th>
            <th>Keterangan</th>
            <th style="width: 12%" class="text-right">H. Jual</th>
            <th style="width: 12%" class="text-right">HPP</th>
            <th style="width: 10%" class="text-right">Diskon</th>
            <th style="width: 12%" class="text-right">Laba Rugi</th>
        </tr>
    </thead>
    <tbody>
        @forelse($reportData as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row['tanggal'] }}</td>
                <td class="nowrap">{{ $row['no_faktur'] }}</td>
                <td class="nowrap">{{ $row['keterangan'] }}</td>
                <td class="text-right tabular-nums">{{ $row['h_jual'] > 0 ? $formatCurrency($row['h_jual']) : '' }}</td>
                <td class="text-right tabular-nums {{ $row['hpp'] < 0 ? 'text-red' : '' }}">
                    {{ $row['hpp'] != 0 ? $formatCurrency($row['hpp']) : '' }}
                </td>
                <td class="text-right tabular-nums">{{ $row['diskon'] > 0 ? $formatCurrency($row['diskon']) : '' }}</td>
                <td class="text-right tabular-nums {{ $row['laba_rugi'] < 0 ? 'text-red' : '' }}">
                    {{ $formatCurrency($row['laba_rugi']) }}
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="8" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="4" class="text-right">TOTAL</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalHJual) }}</td>
            <td class="text-right tabular-nums {{ $totalHpp < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalHpp) }}</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalDiskon) }}</td>
            <td class="text-right tabular-nums {{ $totalLabaRugi < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalLabaRugi) }}</td>
        </tr>
    </tbody>
</table>
@endsection
