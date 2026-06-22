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
            <th style="width: 4%" class="text-center">No</th>
            <th style="width: 10%" class="nowrap">Tanggal</th>
            <th style="width: 12%" class="nowrap">No. Faktur</th>
            <th>Supplier</th>
            <th style="width: 10%" class="nowrap">Operator</th>
            <th style="width: 7%" class="nowrap">Pemb.</th>
            <th style="width: 10%" class="text-right">Jumlah</th>
            <th style="width: 10%" class="text-right">Retur</th>
            <th style="width: 10%" class="text-right">Total Net</th>
            <th style="width: 11%" class="text-right">Hutang</th>
        </tr>
    </thead>
    @forelse($receivings as $index => $row)
        @php
            $rowReturned = $row->purchaseReturns->sum('total_nominal');
            $rowNet = $row->nilai_faktur - $rowReturned;
            $rowPaid = $row->payments->sum('jumlah_bayar');
            $rowCredit = $row->creditSettlements->sum('amount');
            $rowHutang = max(0, $row->nilai_faktur - ($rowPaid + $rowCredit));
        @endphp
        <tbody class="avoid-break">
            <!-- Parent Row -->
            <tr class="purchase-parent-row">
                <td class="text-center">{{ $index + 1 }}</td>
                <td class="nowrap">{{ $row->tanggal_terima->format('d/m/Y') }}</td>
                <td class="nowrap">{{ $row->nomor_faktur ?? $row->nomor_penerimaan }}</td>
                <td>{{ $row->supplier ?: ($row->supplier_relationship->nama ?? '-') }}</td>
                <td class="nowrap">{{ $row->user->name ?? '-' }}</td>
                <td class="nowrap">{{ $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($row->nilai_faktur) }}</td>
                <td class="text-right tabular-nums text-red">{{ $rowReturned > 0 ? $formatCurrency($rowReturned) : '-' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($rowNet) }}</td>
                <td class="text-right tabular-nums text-red">{{ $rowHutang > 0 ? $formatCurrency($rowHutang) : 'Rp 0' }}</td>
            </tr>
            
            @if($includeItems)
            <!-- Nested Item List: Daftar Barang -->
            <tr class="detail-row">
                <td></td>
                <td colspan="9" style="padding: 0;">
                    <div class="item-subtable-container" style="margin-bottom: 0; padding-bottom: 8px; border-bottom-right-radius: 0;">
                        <div style="margin-bottom: 8px; font-weight: bold; color: #064e3b; font-size: 10px; text-transform: uppercase; letter-spacing: 0.05em;">Daftar Barang</div>
                        <table class="item-subtable">
                            <thead>
                                <tr>
                                    <th>Nama Barang</th>
                                    <th style="width: 10%">Satuan</th>
                                    <th style="width: 12%" class="text-right">Qty Beli</th>
                                    <th style="width: 12%" class="text-right">Qty Retur</th>
                                    <th style="width: 12%" class="text-right">Net Qty</th>
                                    <th style="width: 18%" class="text-right">Harga Beli</th>
                                    <th style="width: 18%" class="text-right">Subtotal Net</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php
                                    $returnedQuantities = [];
                                    foreach ($row->purchaseReturns as $ret) {
                                        foreach ($ret->items as $retItem) {
                                            $returnedQuantities[$retItem->product_id] = ($returnedQuantities[$retItem->product_id] ?? 0) + $retItem->kuantitas;
                                        }
                                    }
                                @endphp
                                @foreach($row->items as $item)
                                    @php
                                        $retQty = $returnedQuantities[$item->product_id] ?? 0;
                                        $netQty = max(0, $item->kuantitas - $retQty);
                                    @endphp
                                    <tr>
                                        <td>{{ $item->product->nama ?? 'Produk Dihapus' }}</td>
                                        <td>PCS</td>
                                        <td class="text-right tabular-nums">{{ $item->kuantitas }}</td>
                                        <td class="text-right tabular-nums text-red">{{ $retQty > 0 ? $retQty : '-' }}</td>
                                        <td class="text-right tabular-nums">{{ $netQty }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($item->harga_beli) }}</td>
                                        <td class="text-right tabular-nums">{{ $formatCurrency($netQty * $item->harga_beli) }}</td>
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
                $refundSettlements = [];
                foreach ($row->purchaseReturns as $ret) {
                    foreach ($ret->settlements as $settlement) {
                        if ($settlement->resolution_type === 'refund') {
                            $refundSettlements[] = $settlement;
                        }
                    }
                }
                $hasHistory = $row->payments->isNotEmpty() || $row->creditSettlements->isNotEmpty() || count($refundSettlements) > 0;
            @endphp
            <tr class="detail-row">
                <td></td>
                <td colspan="9" style="padding: 0;">
                    @if($hasHistory)
                        <div class="item-subtable-container" style="margin-top: 0; padding-top: 8px; border-top-right-radius: 0; border-top: 1px dashed #a7f3d0; border-top-left-radius: 0;">
                            <div style="margin-bottom: 8px; font-weight: bold; color: #064e3b; font-size: 10px; text-transform: uppercase; letter-spacing: 0.05em;">Riwayat Pembayaran</div>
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
                                    @foreach($row->payments as $payment)
                                        <tr>
                                            <td>{{ $payment->tanggal_bayar->format('d/m/Y') }}</td>
                                            <td>{{ $payment->nomor_pembayaran }}</td>
                                            <td>{{ strtoupper($payment->metode_pembayaran) }} {{ $payment->cashAccount ? '(' . $payment->cashAccount->nama . ')' : '' }}</td>
                                            <td>{{ $payment->catatan ?? 'Pembayaran Supplier' }}</td>
                                            <td class="text-right tabular-nums">{{ $formatCurrency($payment->jumlah_bayar) }}</td>
                                        </tr>
                                    @endforeach
                                    @foreach($row->creditSettlements as $settlement)
                                        <tr>
                                            <td>{{ $settlement->created_at->format('d/m/Y') }}</td>
                                            <td>{{ $settlement->nomor_transaksi ?? '-' }}</td>
                                            <td>POTONG RETUR</td>
                                            <td>Penyelesaian Retur: {{ $settlement->purchaseReturn->nomor_retur ?? '-' }}</td>
                                            <td class="text-right tabular-nums text-red">{{ $formatCurrency($settlement->amount) }}</td>
                                        </tr>
                                    @endforeach
                                    @foreach($refundSettlements as $settlement)
                                        <tr>
                                            <td>{{ $settlement->created_at->format('d/m/Y') }}</td>
                                            <td>{{ $settlement->nomor_transaksi ?? '-' }}</td>
                                            <td>REFUND ({{ $settlement->cashAccount->nama ?? '-' }})</td>
                                            <td>Pengembalian Uang (Retur: {{ $settlement->purchaseReturn->nomor_retur ?? '-' }})</td>
                                            <td class="text-right tabular-nums text-red">-{{ $formatCurrency($settlement->amount) }}</td>
                                        </tr>
                                    @endforeach
                                    @php
                                        $totalPaid = $row->payments->sum('jumlah_bayar');
                                        $totalCredits = $row->creditSettlements->sum('amount');
                                        $totalGrossPaid = $totalPaid + $totalCredits;
                                        $totalRefunds = collect($refundSettlements)->sum('amount');
                                        $totalNetPaid = $totalGrossPaid - $totalRefunds;
                                        $sisaHutang = max(0, $row->nilai_faktur - $totalGrossPaid);
                                    @endphp
                                    @if($totalRefunds > 0)
                                        <tr style="font-weight: bold; background-color: #ecfdf5;">
                                            <td colspan="4" class="text-right" style="border-top: 1px solid #a7f3d0 !important;">TOTAL DIBAYAR (KOTOR)</td>
                                            <td class="text-right tabular-nums" style="border-top: 1px solid #a7f3d0 !important;">{{ $formatCurrency($totalGrossPaid) }}</td>
                                        </tr>
                                        <tr style="font-weight: bold; background-color: #fff1f2; color: #e11d48;">
                                            <td colspan="4" class="text-right" style="border-top: 1px solid #fecdd3 !important;">PENGEMBALIAN DANA (REFUND)</td>
                                            <td class="text-right tabular-nums" style="border-top: 1px solid #fecdd3 !important;">-{{ $formatCurrency($totalRefunds) }}</td>
                                        </tr>
                                        <tr style="font-weight: bold; background-color: #ecfdf5;">
                                            <td colspan="4" class="text-right" style="border-top: 1px solid #a7f3d0 !important;">TOTAL DIBAYAR (BERSIH)</td>
                                            <td class="text-right tabular-nums" style="border-top: 1px solid #a7f3d0 !important;">{{ $formatCurrency($totalNetPaid) }}</td>
                                        </tr>
                                    @else
                                        <tr style="font-weight: bold; background-color: #ecfdf5;">
                                            <td colspan="4" class="text-right" style="border-top: 1px solid #a7f3d0 !important;">TOTAL DIBAYAR</td>
                                            <td class="text-right tabular-nums" style="border-top: 1px solid #a7f3d0 !important;">{{ $formatCurrency($totalGrossPaid) }}</td>
                                        </tr>
                                    @endif
                                    @if($sisaHutang > 0)
                                        <tr style="font-weight: bold; background-color: #fef2f2; color: #991b1b;">
                                            <td colspan="4" class="text-right" style="border-top: 1px solid #fca5a5 !important;">SISA HUTANG</td>
                                            <td class="text-right tabular-nums" style="border-top: 1px solid #fca5a5 !important;">{{ $formatCurrency($sisaHutang) }}</td>
                                        </tr>
                                    @endif
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="item-subtable-container" style="margin-top: 0; padding-top: 12px; border-top-right-radius: 0; border-top: 1px dashed #a7f3d0; border-top-left-radius: 0; padding-bottom: 12px;">
                            <div style="font-style: italic; color: #4b6b5d; font-size: 10px;">Belum ada riwayat pembayaran.</div>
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
    @if($receivings->isNotEmpty())
        <tbody>
            <tr class="total-row">
                <td colspan="6" class="text-right">TOTAL</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totalAmount) }}</td>
                <td class="text-right tabular-nums text-red">{{ $totalRetur > 0 ? $formatCurrency($totalRetur) : '-' }}</td>
                <td class="text-right tabular-nums">{{ $formatCurrency($totalNet) }}</td>
                <td class="text-right tabular-nums text-red">{{ $totalHutang > 0 ? $formatCurrency($totalHutang) : 'Rp 0' }}</td>
            </tr>
        </tbody>
    @endif
</table>
@endsection
