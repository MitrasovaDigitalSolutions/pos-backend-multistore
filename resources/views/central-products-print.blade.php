@extends('layouts.print-report')
@section('title', 'Laporan Terpusat - Produk per Cabang')
@section('content')
@php
    $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
    $formatQty = static fn ($qty) => rtrim(rtrim(number_format((float) $qty, 3, ',', '.'), '0'), ',');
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
            <div style="font-size: 9px; color: #4b6b5d; margin-bottom: 2px;">
                Daftar seluruh produk per cabang — termasuk produk dengan stok 0 (kondisi stok saat ini).
            </div>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">LAPORAN STOK TERPUSAT</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Laporan:</span> Produk per Cabang</div>
                <div class="meta-item"><span class="meta-label">Jumlah Cabang:</span> {{ $totals['stores_count'] }}</div>
                <div class="meta-item"><span class="meta-label">Jumlah SKU:</span> {{ number_format((int) $totals['sku_count'], 0, ',', '.') }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

@forelse($stores as $store)
    <table class="report-table" style="margin-top: 18px;">
        <thead>
            <tr>
                <th colspan="9" style="border-bottom: 2px solid #059669; background-color: #f0fdf4; font-size: 10px; letter-spacing: 0.06em; padding: 4px 6px;">
                    {{ $store['store_name'] }}
                    @if($store['is_central'])
                        <span style="display: inline-block; background: #064e3b; color: #ffffff; font-size: 7px; font-weight: 700; letter-spacing: 0.05em; padding: 1px 5px; border-radius: 3px; margin-left: 6px; vertical-align: middle;">PUSAT</span>
                    @endif
                    <span style="float: right; font-weight: 600; color: #4b6b5d; text-transform: none; letter-spacing: 0;">
                        {{ count($store['products']) }} SKU &middot; {{ $formatQty($store['totals']['total_qty']) }} pcs &middot; Nilai {{ $formatCurrency($store['totals']['stock_value']) }}
                    </span>
                </th>
            </tr>
            <tr>
                <th style="width: 3%" class="text-center">No</th>
                <th style="width: 13%">Barcode</th>
                <th style="width: 27%">Nama Produk</th>
                <th style="width: 12%">Merek</th>
                <th style="width: 7%">Tipe</th>
                <th style="width: 8%" class="text-right">Stok</th>
                <th style="width: 10%" class="text-right">Harga Beli</th>
                <th style="width: 10%" class="text-right">Harga Jual</th>
                <th style="width: 10%" class="text-right">Nilai Stok</th>
            </tr>
        </thead>
        <tbody>
            @forelse($store['products'] as $index => $p)
                <tr @if((float) $p['stok'] <= 0) style="background-color: #fef2f2;" @endif>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td class="nowrap">{{ $p['barcode'] ?? '-' }}</td>
                    <td>{{ $p['nama'] }}</td>
                    <td>{{ $p['merek'] ?: '-' }}</td>
                    <td class="text-center">{{ $p['is_jasa'] ? 'Jasa' : 'Produk' }}</td>
                    <td class="text-right tabular-nums @if((float) $p['stok'] <= 0) text-red @endif">{{ $formatQty($p['stok']) }}</td>
                    <td class="text-right tabular-nums">{{ $formatCurrency($p['harga_beli']) }}</td>
                    <td class="text-right tabular-nums">{{ $formatCurrency($p['harga_jual']) }}</td>
                    <td class="text-right tabular-nums">{{ $formatCurrency($p['nilai_stok']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="text-center" style="padding: 10px 0; color: #64748b;">Tidak ada produk terdaftar pada cabang ini.</td>
                </tr>
            @endforelse
            @if(count($store['products']) > 0)
                <tr class="total-row">
                    <td colspan="5" class="text-right">SUBTOTAL {{ mb_strtoupper($store['store_name']) }}</td>
                    <td class="text-right tabular-nums">{{ $formatQty($store['totals']['total_qty']) }}</td>
                    <td class="text-right tabular-nums">-</td>
                    <td class="text-right tabular-nums">-</td>
                    <td class="text-right tabular-nums">{{ $formatCurrency($store['totals']['stock_value']) }}</td>
                </tr>
            @endif
        </tbody>
    </table>
@empty
    <table class="report-table">
        <tbody>
            <tr>
                <td class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data.</td>
            </tr>
        </tbody>
    </table>
@endforelse

@if(count($stores) > 0)
    <table class="report-table" style="margin-top: 18px;">
        <tbody>
            <tr class="total-row">
                <td style="width: 3%"></td>
                <td style="width: 13%"></td>
                <td style="width: 27%" class="text-right">TOTAL SEMUA CABANG</td>
                <td style="width: 12%"></td>
                <td style="width: 7%" class="text-center">{{ number_format((int) $totals['sku_count'], 0, ',', '.') }} SKU</td>
                <td style="width: 8%" class="text-right tabular-nums">{{ $formatQty($totals['total_qty']) }}</td>
                <td style="width: 10%"></td>
                <td style="width: 10%"></td>
                <td style="width: 10%" class="text-right tabular-nums">{{ $formatCurrency($totals['stock_value']) }}</td>
            </tr>
        </tbody>
    </table>
@endif

<div style="margin-top: 12px; font-size: 8px; color: #64748b; line-height: 1.5;">
    <strong style="color: #475569;">Catatan:</strong> Stok = kondisi stok saat ini per cabang (produk dengan stok 0 tetap ditampilkan).
    Nilai stok = stok &times; harga beli. Harga beli/jual mengikuti harga per cabang (product_stores).
</div>
@endsection
