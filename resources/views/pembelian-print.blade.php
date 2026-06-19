@extends('layouts.print-report')
@section('title', 'Laporan Pembelian')
@section('content')
@php
    $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));
@endphp

<style>
    .item-subtable {
        width: 95%;
        margin: 4px 0 8px auto;
        border-collapse: collapse;
    }
    .item-subtable th {
        border-top: 1px dotted #9ca3af !important;
        border-bottom: 1px dotted #9ca3af !important;
        background-color: transparent !important;
        font-weight: normal !important;
        font-size: 10px;
        padding: 3px 4px !important;
    }
    .item-subtable td {
        border-bottom: none !important;
        font-size: 10px;
        padding: 3px 4px !important;
        color: #374151;
    }
</style>

<div class="report-header">
    <div class="company-name">{{ $storeName }}</div>
    @if($storeAddress)
        <div class="company-address">{{ $storeAddress }}</div>
    @endif
    
    <div class="report-title">LAPORAN PEMBELIAN</div>
    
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
            <th>SUPPLIER</th>
            <th style="width: 12%">OPERATOR</th>
            <th style="width: 12%">PEMB</th>
            <th style="width: 8%" class="text-right">DISC (%)</th>
            <th style="width: 8%" class="text-right">PPN (%)</th>
            <th style="width: 15%" class="text-right">JUMLAH</th>
        </tr>
    </thead>
    <tbody>
        @forelse($receivings as $index => $row)
            <!-- Parent Row -->
            <tr style="background-color: #f9fafb; font-weight: bold;">
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ $row->tanggal_terima->format('d/m/Y') }}</td>
                <td>{{ $row->nomor_faktur ?? $row->nomor_penerimaan }}</td>
                <td>{{ $row->supplier ?: ($row->supplier_relationship->nama ?? '-') }}</td>
                <td>{{ $row->user->name ?? '-' }}</td>
                <td>{{ $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO' }}</td>
                <td class="text-right">0</td>
                <td class="text-right">0</td>
                <td class="text-right">{{ $formatCurrency($row->nilai_faktur) }}</td>
            </tr>
            
            <!-- Nested Item List -->
            <tr>
                <td></td>
                <td colspan="8" style="padding: 0;">
                    <table class="item-subtable">
                          <thead>
                              <tr>
                                  <th>NAMA BARANG</th>
                                  <th style="width: 15%">SATUAN</th>
                                  <th style="width: 15%" class="text-right">QTY</th>
                                  <th style="width: 20%" class="text-right">HARGA BELI</th>
                                  <th style="width: 20%" class="text-right">SUBTOTAL</th>
                              </tr>
                          </thead>
                          <tbody>
                              @foreach($row->items as $item)
                                  <tr>
                                      <td>*** {{ $item->product->nama ?? 'Produk Dihapus' }}</td>
                                      <td>PCS</td>
                                      <td class="text-right">{{ $item->kuantitas }}</td>
                                      <td class="text-right">{{ $formatCurrency($item->harga_beli) }}</td>
                                      <td class="text-right">{{ $formatCurrency($item->kuantitas * $item->harga_beli) }}</td>
                                  </tr>
                              @endforeach
                          </tbody>
                      </table>
                  </td>
              </tr>
          @empty
              <tr>
                  <td colspan="9" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
              </tr>
          @endforelse
          
          <tr class="total-row">
              <td colspan="8" class="text-right">TOTAL</td>
              <td class="text-right">{{ $formatCurrency($totalAmount) }}</td>
          </tr>
      </tbody>
  </table>
  @endsection
  
