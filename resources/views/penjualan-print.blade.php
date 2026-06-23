@extends('layouts.print-report')
@section('title', 'Laporan Penjualan')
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
            <th style="width: 4%" class="text-center">No</th>
            <th style="width: 10%" class="nowrap">Tanggal</th>
            <th style="width: 14%" class="nowrap">No. Transaksi</th>
            <th>Pelanggan</th>
            <th style="width: 11%" class="nowrap">Operator</th>
            <th style="width: 8%" class="nowrap">Pemb.</th>
            <th style="width: 10%" class="text-right">Jumlah</th>
            <th style="width: 10%" class="text-right">Retur</th>
            <th style="width: 10%" class="text-right">Total Net</th>
            <th style="width: 11%" class="text-right">Piutang</th>
        </tr>
    </thead>
    @forelse($sales as $index => $row)
        @php
            $rowReturned = 0;
            $rowNet = $row->total - $rowReturned;
            $rowHutang = 0; // POS checkouts are always paid in full
        @endphp
        <tbody class="avoid-break">
            <!-- Parent Row -->
            <tr class="purchase-parent-row">
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row->created_at->format('d/m/Y') }}</td>
                <td class="nowrap">{{ $row->nomor_transaksi }}</td>
                <td>Umum</td>
                <td class="nowrap">{{ $row->user->name ?? '-' }}</td>
                <td class="nowrap">LUNAS</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row->total) }}</td>
                <td class="text-right tabular-nums text-red">-</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($rowNet) }}</td>
                <td class="text-right tabular-nums text-slate-400">Rp 0</td>
            </tr>
            
            @if($includeItems)
            <!-- Nested Item List: Daftar Barang -->
            <tr class="detail-row">
                <td></td>
                <td colspan="9" style="padding: 0;">
                    <div class="item-subtable-container" style="margin-bottom: 0; padding-bottom: 6px; border-bottom-right-radius: 0;">
                        <div class="item-subtable-title">Daftar Barang</div>
                        <table class="item-subtable">
                            <thead>
                                <tr>
                                    <th>Nama Barang</th>
                                    <th style="width: 10%">Satuan</th>
                                    <th style="width: 12%" class="text-right">Qty Jual</th>
                                    <th style="width: 12%" class="text-right">Qty Retur</th>
                                    <th style="width: 12%" class="text-right">Net Qty</th>
                                    <th style="width: 18%" class="text-right">Harga Jual</th>
                                    <th style="width: 18%" class="text-right">Subtotal Net</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($row->items as $item)
                                    <tr>
                                        <td>{{ $item->nama_produk ?? ($item->product->nama ?? 'Produk Dihapus') }}</td>
                                        <td>PCS</td>
                                        <td class="text-right tabular-nums">{{ $item->kuantitas }}</td>
                                        <td class="text-right tabular-nums text-red">-</td>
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

        @if($includePayments)
        <tbody class="avoid-break">
            <!-- Nested Item List: Riwayat Pembayaran -->
            @php
                $history = [];
                if ($row->metode_pembayaran === 'split') {
                    $cashAmount = (int) $row->cash_amount;
                    $cardAmount = (int) $row->card_amount;

                    if ($cashAmount > 0) {
                        $history[] = [
                            'tanggal' => $row->created_at->format('d/m/Y'),
                            'no_pembayaran_ref' => $row->nomor_transaksi,
                            'metode_akun' => 'CASH',
                            'keterangan' => 'Pembayaran Tunai (Split)',
                            'jumlah_bayar' => $cashAmount,
                        ];
                    }

                    if ($cardAmount > 0) {
                        $cardMethod = strtoupper($row->jenis_kartu ?: 'CARD');
                        if ($row->nomor_kartu_akhir) {
                            $cardMethod .= ' (xxxx-' . $row->nomor_kartu_akhir . ')';
                        }
                        $history[] = [
                            'tanggal' => $row->created_at->format('d/m/Y'),
                            'no_pembayaran_ref' => $row->referensi_edc ?? '-',
                            'metode_akun' => $cardMethod,
                            'keterangan' => $row->referensi_edc ? 'EDC Ref: ' . $row->referensi_edc : 'Pembayaran Kartu (Split)',
                            'jumlah_bayar' => $cardAmount,
                        ];
                    }
                } else if ($row->metode_pembayaran === 'cash') {
                    $history[] = [
                        'tanggal' => $row->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $row->nomor_transaksi,
                        'metode_akun' => 'CASH',
                        'keterangan' => 'Pembayaran Tunai',
                        'jumlah_bayar' => (int) $row->total,
                    ];
                } else if ($row->metode_pembayaran === 'card') {
                    $cardMethod = strtoupper($row->jenis_kartu ?: 'CARD');
                    if ($row->nomor_kartu_akhir) {
                        $cardMethod .= ' (xxxx-' . $row->nomor_kartu_akhir . ')';
                    }
                    $history[] = [
                        'tanggal' => $row->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $row->referensi_edc ?? '-',
                        'metode_akun' => $cardMethod,
                        'keterangan' => $row->referensi_edc ? 'EDC Ref: ' . $row->referensi_edc : 'Pembayaran Kartu',
                        'jumlah_bayar' => (int) $row->total,
                    ];
                }
                $hasHistory = count($history) > 0;
            @endphp
            <tr class="detail-row">
                <td></td>
                <td colspan="9" style="padding: 0;">
                    @if($hasHistory)
                        <div class="item-subtable-container" style="margin-top: 0; padding-top: 6px; border-top-right-radius: 0; border-top: 1px dashed #a7f3d0; border-top-left-radius: 0;">
                            <div class="item-subtable-title">Riwayat Pembayaran</div>
                            <table class="item-subtable" style="margin-bottom: 8px;">
                                <thead>
                                    <tr>
                                        <th>Tanggal</th>
                                        <th>No. Pembayaran / Ref</th>
                                        <th>Metode / Akun</th>
                                        <th>Keterangan</th>
                                        <th style="width: 20%" class="text-right">Jumlah Bayar</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($history as $payment)
                                        <tr>
                                            <td>{{ $payment['tanggal'] }}</td>
                                            <td>{{ $payment['no_pembayaran_ref'] }}</td>
                                            <td>{{ $payment['metode_akun'] }}</td>
                                            <td>{{ $payment['keterangan'] }}</td>
                                            <td class="text-right tabular-nums">{{ $formatCurrency($payment['jumlah_bayar']) }}</td>
                                        </tr>
                                    @endforeach
                                    <tr style="font-weight: bold; background-color: #ecfdf5;">
                                        <td colspan="4" class="text-right" style="border-top: 1px solid #a7f3d0 !important;">TOTAL DIBAYAR</td>
                                        <td class="text-right tabular-nums" style="border-top: 1px solid #a7f3d0 !important;">{{ $formatCurrency($row->total) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="item-subtable-container" style="margin-top: 0; padding-top: 6px; border-top-right-radius: 0; border-top: 1px dashed #a7f3d0; border-top-left-radius: 0; padding-bottom: 6px;">
                            <div style="font-style: italic; color: #4b6b5d; font-size: 8.0px;">Belum ada riwayat pembayaran.</div>
                        </div>
                    @endif
                </td>
            </tr>
        </tbody>
        @endif
    @empty
        <tbody>
            <tr>
                <td colspan="10" class="text-center" style="padding: 20px 0; color: #64748b;">Tidak ada data pada periode ini.</td>
            </tr>
        </tbody>
    @endforelse
    @if($sales->isNotEmpty())
        <tbody>
            <tr class="total-row">
                <td colspan="6" class="text-right">TOTAL</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totalAmount) }}</td>
                <td class="text-right tabular-nums text-red">-</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totalNet) }}</td>
                <td class="text-right tabular-nums text-slate-400">Rp 0</td>
            </tr>
        </tbody>
    @endif
</table>
@endsection
