@extends('layouts.print-report')
@section('title', 'Laporan Pengeluaran')
@section('content')
@php
    $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
    $storeName = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_NAME, 'Mitrasova POS');
    $storeAddress = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_ADDRESS);
    $storePhone = \App\Models\AppSetting::getValue(\App\Models\AppSetting::APP_PHONE);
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
            <h1 class="report-title">LAPORAN OPERASIONAL PENGELUARAN</h1>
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
            <th style="width: 18%" class="nowrap">No. Pengeluaran</th>
            <th style="width: 18%" class="nowrap">Nama Operasional</th>
            <th>Catatan</th>
            <th style="width: 15%" class="nowrap">Sumber Kas</th>
            <th style="width: 13%" class="text-right">Jumlah</th>
        </tr>
    </thead>
    <tbody>
        @forelse($expenses as $index => $row)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row->tanggal->format('d/m/Y') }}</td>
                <td class="nowrap">{{ $row->nomor_pengeluaran }}</td>
                <td class="nowrap">{{ $row->category->nama ?? 'Umum' }}</td>
                <td>{{ $row->catatan ?? '-' }}</td>
                <td class="nowrap">{{ $row->cashAccount->nama ?? '-' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row->amount) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="7" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="6" class="text-right">TOTAL</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalAmount) }}</td>
        </tr>
    </tbody>
</table>
@endsection
