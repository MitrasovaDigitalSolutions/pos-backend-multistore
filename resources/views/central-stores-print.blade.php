@extends('layouts.print-report')
@section('title', 'Laporan Terpusat - Perbandingan Cabang')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitrasova POS Demo'));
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
            <h1 class="report-title">LAPORAN TERPUSAT</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Periode:</span> {{ $from->format('d/m/Y') }} s/d {{ $to->format('d/m/Y') }}</div>
                <div class="meta-item"><span class="meta-label">Jumlah Cabang:</span> {{ count($stores) }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<div style="font-size: 9px; color: #4b6b5d; margin-bottom: 2px;">Perbandingan Kinerja Antar Cabang (seluruh toko aktif)</div>

<table class="report-table">
    <thead>
        <tr>
            <th style="width: 3%" class="text-center">No</th>
            <th>Cabang</th>
            <th style="width: 8%" class="text-right">Transaksi</th>
            <th style="width: 11%" class="text-right">Penjualan</th>
            <th style="width: 11%" class="text-right">Rata-rata / Trx</th>
            <th style="width: 11%" class="text-right">Laba Kotor</th>
            <th style="width: 7%" class="text-right">Margin</th>
            <th style="width: 11%" class="text-right">Pengeluaran</th>
            <th style="width: 12%" class="text-right">Laba Bersih</th>
            <th style="width: 11%" class="text-right">Nilai Stok</th>
        </tr>
    </thead>
    <tbody>
        @forelse($stores as $index => $store)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">
                    {{ $store['store_name'] }}
                    @if($store['is_central'])
                        <span style="display: inline-block; background: #064e3b; color: #ffffff; font-size: 6.5px; font-weight: 700; letter-spacing: 0.05em; padding: 1px 4px; border-radius: 3px; margin-left: 4px; vertical-align: middle;">PUSAT</span>
                    @endif
                </td>
                <td class="text-right tabular-nums">{{ number_format((int) $store['sales_count'], 0, ',', '.') }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($store['net_sales']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($store['average_transaction_value']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($store['gross_profit']) }}</td>
                <td class="text-right tabular-nums">{{ number_format((float) $store['profit_margin'], 2, ',', '.') }}%</td>
                <td class="text-right tabular-nums text-red">{{ $formatCurrency($store['total_expenses']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($store['net_profit']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($store['stock_value']) }}</td>
            </tr>
        @empty
            <tr>
                <td colspan="10" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        @if(count($stores) > 0)
            <tr class="total-row">
                <td colspan="2" class="text-right">TOTAL SEMUA CABANG</td>
                <td class="text-right tabular-nums">{{ number_format((int) $totals['sales_count'], 0, ',', '.') }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totals['net_sales']) }}</td>
                <td class="text-right tabular-nums">-</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totals['gross_profit']) }}</td>
                <td class="text-right tabular-nums">-</td>
                <td class="text-right tabular-nums text-red">{{ $formatCurrency($totals['total_expenses']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totals['net_profit']) }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totals['stock_value']) }}</td>
            </tr>
        @endif
    </tbody>
</table>

<div style="margin-top: 12px; font-size: 8px; color: #64748b; line-height: 1.5;">
    <strong style="color: #475569;">Catatan:</strong> Penjualan = total transaksi selesai (completed) pada periode. Pengeluaran = beban non-void pada periode.
    Nilai stok = stok saat ini &times; harga beli (produk jasa tidak termasuk). Margin = laba kotor &divide; penjualan bersih.
</div>
@endsection
