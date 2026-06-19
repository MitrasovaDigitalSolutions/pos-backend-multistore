@extends('layouts.print-report')
@section('title', 'Laporan Laba Rugi')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));
@endphp

<div class="report-header">
    <div class="company-name">{{ $storeName }}</div>
    @if($storeAddress)
        <div class="company-address">{{ $storeAddress }}</div>
    @endif
    
    <div class="report-title">LAPORAN LABA RUGI</div>
    
    <div class="report-meta">
        <div>BULAN / PERIODE: {{ $from->format('d/m/Y') }} S/D {{ $to->format('d/m/Y') }}</div>
        <div>TANGGAL CETAK: {{ now()->format('d/m/Y H:i') }}</div>
    </div>
</div>

<table class="report-table">
    <thead>
        <tr>
            <th style="width: 5%">NO</th>
            <th style="width: 12%">TANGGAL</th>
            <th style="width: 18%">NO. FAKTUR</th>
            <th>KETERANGAN</th>
            <th style="width: 15%" class="text-right">H.JUAL</th>
            <th style="width: 15%" class="text-right">HPP</th>
            <th style="width: 10%" class="text-right">DISKON</th>
            <th style="width: 15%" class="text-right">LABA RUGI</th>
        </tr>
    </thead>
    <tbody>
        @forelse($reportData as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ $row['tanggal'] }}</td>
                <td>{{ $row['no_faktur'] }}</td>
                <td>{{ $row['keterangan'] }}</td>
                <td class="text-right">{{ $row['h_jual'] > 0 ? $formatCurrency($row['h_jual']) : '' }}</td>
                <td class="text-right {{ $row['hpp'] < 0 ? 'text-red' : '' }}">
                    {{ $row['hpp'] != 0 ? $formatCurrency($row['hpp']) : '' }}
                </td>
                <td class="text-right">{{ $row['diskon'] > 0 ? $formatCurrency($row['diskon']) : '' }}</td>
                <td class="text-right {{ $row['laba_rugi'] < 0 ? 'text-red' : '' }}">
                    {{ $formatCurrency($row['laba_rugi']) }}
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="8" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="4" class="text-right">TOTAL</td>
            <td class="text-right">{{ $formatCurrency($totalHJual) }}</td>
            <td class="text-right {{ $totalHpp < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalHpp) }}</td>
            <td class="text-right">{{ $formatCurrency($totalDiskon) }}</td>
            <td class="text-right {{ $totalLabaRugi < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalLabaRugi) }}</td>
        </tr>
    </tbody>
</table>
@endsection
