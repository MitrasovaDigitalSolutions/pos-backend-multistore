@extends('layouts.print-report')
@section('title', 'Laporan Penjualan')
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
            <h1 class="report-title">LAPORAN PENJUALAN</h1>
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Periode:</span> {{ $from->format('d/m/Y') }} s/d {{ $to->format('d/m/Y') }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>

<table class="report-table">
    <thead>
        <tr>
            <th style="width: 5%" class="text-center">No</th>
            <th style="width: 15%" class="nowrap">Tanggal</th>
            <th style="width: 30%" class="nowrap">No. Transaksi</th>
            <th style="width: 25%" class="nowrap">Operator</th>
            <th style="width: 25%" class="text-right">Jumlah</th>
        </tr>
    </thead>
    @forelse($sales as $index => $row)
        <tbody class="avoid-break">
            <!-- Parent Row -->
            <tr class="purchase-parent-row">
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row->created_at->format('d/m/Y') }}</td>
                <td class="nowrap">{{ $row->nomor_transaksi }}</td>
                <td class="nowrap">{{ $row->user->name ?? '-' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row->total) }}</td>
            </tr>
            
            @if($includeItems)
            <!-- Nested Item List: Daftar Barang -->
            <tr class="detail-row">
                <td></td>
                <td colspan="4" style="padding: 0;">
                    <div class="item-subtable-container" style="margin-bottom: 0; padding-bottom: 6px; border-bottom-right-radius: 0;">
                        <div class="item-subtable-title">Daftar Barang</div>
                        <table class="item-subtable">
                            <thead>
                                <tr>
                                    <th>Nama Barang</th>
                                    <th style="width: 15%">Satuan</th>
                                    <th style="width: 15%" class="text-right">Qty</th>
                                    <th style="width: 25%" class="text-right">Harga Jual</th>
                                    <th style="width: 25%" class="text-right">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($row->items as $item)
                                    <tr>
                                        <td>{{ $item->nama_produk ?? ($item->product->nama ?? 'Produk Dihapus') }}</td>
                                        <td>PCS</td>
                                        <td class="text-right tabular-nums">{{ $item->kuantitas }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($item->harga_satuan) }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($item->subtotal) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </td>
            </tr>
            @endif
        </tbody>
    @empty
        <tbody>
            <tr>
                <td colspan="5" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        </tbody>
    @endforelse
    @if($sales->isNotEmpty())
        <tbody>
            <tr class="total-row">
                <td colspan="4" class="text-right">TOTAL</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totalAmount) }}</td>
            </tr>
        </tbody>
    @endif
</table>
@endsection
