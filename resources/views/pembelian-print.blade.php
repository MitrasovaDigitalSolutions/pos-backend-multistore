@extends('layouts.print-report')
@section('title', 'Laporan Pembelian')
@section('content')
@php
    $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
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
            <h1 class="report-title">LAPORAN PEMBELIAN</h1>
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
            <th style="width: 12%">Tanggal</th>
            <th style="width: 18%">No. Faktur</th>
            <th>Supplier</th>
            <th style="width: 12%">Operator</th>
            <th style="width: 12%">Pemb.</th>
            <th style="width: 8%" class="text-right">Disc (%)</th>
            <th style="width: 8%" class="text-right">PPN (%)</th>
            <th style="width: 15%" class="text-right">Jumlah</th>
        </tr>
    </thead>
    <tbody>
        @forelse($receivings as $index => $row)
            <!-- Parent Row -->
            <tr class="purchase-parent-row">
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ $row->tanggal_terima->format('d/m/Y') }}</td>
                <td>{{ $row->nomor_faktur ?? $row->nomor_penerimaan }}</td>
                <td>{{ $row->supplier ?: ($row->supplier_relationship->nama ?? '-') }}</td>
                <td>{{ $row->user->name ?? '-' }}</td>
                <td>{{ $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO' }}</td>
                <td class="text-right tabular-nums">0</td>
                <td class="text-right tabular-nums">0</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row->nilai_faktur) }}</td>
            </tr>
            
            <!-- Nested Item List -->
            <tr class="detail-row">
                <td></td>
                <td colspan="8" style="padding: 0;">
                    <div class="item-subtable-container">
                        <table class="item-subtable">
                            <thead>
                                <tr>
                                    <th>Nama Barang</th>
                                    <th style="width: 15%">Satuan</th>
                                    <th style="width: 15%" class="text-right">Qty</th>
                                    <th style="width: 20%" class="text-right">Harga Beli</th>
                                    <th style="width: 20%" class="text-right">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($row->items as $item)
                                    <tr>
                                        <td>{{ $item->product->nama ?? 'Produk Dihapus' }}</td>
                                        <td>PCS</td>
                                        <td class="text-right tabular-nums">{{ $item->kuantitas }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($item->harga_beli) }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($item->kuantitas * $item->harga_beli) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="9" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        @endforelse
        
        <tr class="total-row">
            <td colspan="8" class="text-right">TOTAL</td>
            <td class="text-right tabular-nums">{{ $formatCurrency($totalAmount) }}</td>
        </tr>
    </tbody>
</table>
@endsection
