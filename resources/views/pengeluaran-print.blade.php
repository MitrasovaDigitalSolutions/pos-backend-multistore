@extends('layouts.print-report')
@section('title', 'Laporan Pengeluaran')
@section('content')
@php
    $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));
@endphp

<div class="report-header">
    <div class="company-name">{{ $storeName }}</div>
    @if($storeAddress)
        <div class="company-address">{{ $storeAddress }}</div>
    @endif
    
    <div class="report-title">LAPORAN OPERASIONAL PENGELUARAN</div>
    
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
            <th style="width: 18%">NO. PENGELUARAN</th>
            <th style="width: 20%">NAMA OPERASIONAL</th>
            <th>CATATAN</th>
            <th style="width: 15%">SUMBER KAS</th>
            <th style="width: 15%" class="text-right">JUMLAH</th>
        </tr>
    </thead>
    <tbody>
        @forelse($expenses as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ $row->tanggal->format('d/m/Y') }}</td>
                <td>{{ $row->nomor_pengeluaran }}</td>
                <td>{{ $row->category->nama ?? 'Umum' }}</td>
                <td>{{ $row->catatan ?? '-' }}</td>
                <td>{{ $row->cashAccount->nama ?? '-' }}</td>
                <td class="text-right">{{ $formatCurrency($row->amount) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="7" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="6" class="text-right">TOTAL</td>
            <td class="text-right">{{ $formatCurrency($totalAmount) }}</td>
        </tr>
    </tbody>
</table>
@endsection
