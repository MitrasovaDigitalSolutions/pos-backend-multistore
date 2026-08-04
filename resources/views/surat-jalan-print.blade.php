@extends('layouts.print-report')
@section('title', 'Surat Jalan')
@section('content')
@php
    $settings = \App\Models\AppSetting::whereIn('key', ['app_name', 'app_address', 'app_phone'])->pluck('value', 'key');
    $storeName = $settings['app_name'] ?? 'Mitrasova POS';
    $storeAddress = $settings['app_address'] ?? '';
    $storePhone = $settings['app_phone'] ?? '';
@endphp

<style>
    .sj-header { margin-bottom: 20px; }
    .sj-title { text-align: center; font-size: 1.5rem; font-weight: bold; margin-bottom: 20px; }
    .sj-meta { width: 100%; margin-bottom: 20px; }
    .sj-meta td { padding: 4px; vertical-align: top; }
    .sj-meta .label { font-weight: bold; width: 120px; }
    .checkbox-box {
        display: inline-block;
        width: 14px;
        height: 14px;
        border: 1px solid #000;
        vertical-align: middle;
    }
    .signature-area {
        margin-top: 50px;
        width: 100%;
        page-break-inside: avoid;
    }
    .signature-box {
        width: 30%;
        text-align: center;
        float: left;
    }
    .signature-box.right {
        float: right;
    }
    .signature-line {
        margin-top: 80px;
        border-bottom: 1px solid #000;
        width: 80%;
        margin-left: auto;
        margin-right: auto;
    }
    .clear { clear: both; }
</style>

<div class="sj-header">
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
        </tr>
    </table>
</div>

<div class="sj-title">SURAT JALAN</div>

<table class="sj-meta">
    <tr>
        <td class="label">Nomor Surat</td>
        <td>: {{ $transfer->nomor_transfer }}</td>
        <td class="label">Tanggal</td>
        <td>: {{ $transfer->tanggal_kirim ? \Carbon\Carbon::parse($transfer->tanggal_kirim)->translatedFormat('d M Y') : '-' }}</td>
    </tr>
    <tr>
        <td class="label">Asal</td>
        <td>: {{ $transfer->sourceStore->nama ?? '-' }}</td>
        <td class="label">Tujuan</td>
        <td>: {{ $transfer->destinationStore->nama ?? '-' }}</td>
    </tr>
</table>

<table class="report-table">
    <thead>
        <tr>
            <th style="width: 5%" class="text-center">No</th>
            <th style="width: 55%">Nama Barang</th>
            <th style="width: 20%" class="text-right">Qty</th>
            <th style="width: 20%" class="text-center">Cek</th>
        </tr>
    </thead>
    <tbody>
        @foreach($transfer->items as $index => $item)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ $item->product->nama ?? 'Produk Tidak Ditemukan' }}</td>
                <td class="text-right">{{ $item->kuantitas }}</td>
                <td class="text-center">
                    <div class="checkbox-box"></div>
                </td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="signature-area">
    <div class="signature-box">
        <div>Penerima,</div>
        <div class="signature-line"></div>
    </div>
    <div class="signature-box right">
        <div>Pengirim,</div>
        <div class="signature-line"></div>
    </div>
    <div class="clear"></div>
</div>

@endsection