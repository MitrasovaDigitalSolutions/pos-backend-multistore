@extends('layouts.print-report')
@section('title', 'Laporan Neraca')
@section('content')
@php
    $formatNum = static fn ($amount) => $amount < 0 ? '(' . number_format(abs((int) $amount), 0, ',', '.') . ')' : number_format((int) $amount, 0, ',', '.');

    // ponytail: landscape lite — cap Beban Operasional sub-rows to keep report on 1 page.
    // Estimate usable height (pt) from paper, subtract header + base laba rugi rows,
    // reserve one row for the "Lainnya" aggregate. Constants are conservative.
    $paperHeightPt = ($paper_size ?? 'A4') === 'F4' ? 936 : 595;
    $capAvailablePt = $paperHeightPt - 85 - 62; // margins 30mm + report header
    $baseRowsPt = 5 * 17 + (count($revenue) + count($expense)) * 14;
    $landscapeCap = $orientation === 'landscape' ? max(0, floor(($capAvailablePt - $baseRowsPt - 17) / 14)) : PHP_INT_MAX;
@endphp

<style>
    .report-table {
        border-collapse: collapse;
    }
    .report-table th {
        background-color: #0F6A4B !important;
        color: #ffffff !important;
        border-top: 1px solid #0c4a34 !important;
        border-bottom: 2px solid #0c4a34 !important;
        border-right: 1px solid #cbd5e1 !important;
        padding: 4px 6px !important;
        font-size: 8.5px;
    }
    .report-table th:first-child {
        border-left: 1px solid #cbd5e1 !important;
    }
    .report-table td {
        border-bottom: none !important;
        border-right: 1px solid #cbd5e1 !important;
        padding: 3.5px 6px !important;
        font-size: 9.5px;
        color: #061c11;
    }
    .report-table td:first-child {
        border-left: 1px solid #cbd5e1 !important;
    }
    .report-table-striped tbody tr:nth-child(even):not(.total-row):not(.grand-total-row) {
        background-color: transparent !important;
    }
    .code-parent { font-weight: normal; color: #061c11; }
    .code-child { font-weight: normal; color: #061c11; }
    .name-parent { font-weight: normal; color: #061c11; }
    .name-child { font-weight: normal; color: #061c11; }
    .val-parent { font-weight: normal; color: #061c11; }
    .val-child { font-weight: normal; color: #061c11; }

    .report-table tr.group-last-row td {
        border-bottom: 1px solid #cbd5e1 !important;
    }

    .report-table tr.section-header-row td {
        background-color: #f1f5f9 !important;
        color: #0f172a !important;
        font-weight: 700 !important;
        font-size: 9px !important;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        border-top: 1px solid #cbd5e1 !important;
        border-bottom: 1px solid #cbd5e1 !important;
        padding: 4px 6px !important;
    }
    .report-table tr.total-row td {
        background-color: #f8fafc !important;
        color: #064e3b !important;
        font-weight: 700 !important;
        border-top: 1.5px solid #064e3b !important;
        border-bottom: 1.5px solid #064e3b !important;
        padding: 4px 6px !important;
    }
    .report-table tr.grand-total-row td {
        background-color: #f0fdf4 !important;
        color: #064e3b !important;
        font-weight: 700 !important;
        border-top: 1.5px solid #064e3b !important;
        border-bottom: 3px double #064e3b !important;
        padding: 4px 6px !important;
    }

    .signature-section {
        margin-top: 10px;
        page-break-inside: avoid;
    }
    .signature-table {
        width: 100%;
        border-collapse: collapse;
        text-align: center;
        font-size: 8px;
        border: 1px solid #94a3b8;
    }
    .signature-table th {
        background-color: #f1f5f9 !important;
        color: #0f172a !important;
        border: 1px solid #94a3b8 !important;
        padding: 3px !important;
        font-weight: 700 !important;
        font-size: 8px !important;
        width: 33.33%;
        text-align: center !important;
    }
    .signature-table td {
        border: 1px solid #94a3b8 !important;
        height: 38px;
        vertical-align: bottom;
        padding-bottom: 3px !important;
        color: #64748b;
        font-size: 8px !important;
        background-color: #ffffff !important;
    }
</style>

@if($orientation === 'portrait')

    @include('partials.report-block-header', ['title' => 'NERACA', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <table class="report-table report-table-striped" style="margin-top: 5px;">
        <thead>
            <tr>
                <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
            </tr>
            <tr>
                <th style="width:14%" class="text-right">DEBIT</th>
                <th style="width:14%" class="text-right">KREDIT</th>
            </tr>
        </thead>
        <tbody>
            <tr class="section-header-row">
                <td colspan="6">AKTIVA</td>
            </tr>
            @foreach($assets as $row)
                @php
                    $isContra = ($row['saldo_normal'] ?? '') === 'kredit';
                    $lvl = $row['level'] ?? 2;
                    $isParent = !empty($row['is_parent']);
                    $isLast = !empty($row['is_last_in_group']);
                    $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                @endphp
                <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                    <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                    <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                    @if($isParent)
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev'] == 0 ? 0 : ($isContra ? -$row['prev'] : $row['prev'])) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr'] == 0 ? 0 : ($isContra ? -$row['curr'] : $row['curr'])) }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="total-row">
                <td colspan="2" class="text-right">JUMLAH AKTIVA</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['curr']) }}</td>
            </tr>

            <tr class="section-header-row">
                <td colspan="6">PASIVA</td>
            </tr>
            @foreach($pasiva as $row)
                @php
                    $isShu = !empty($row['is_shu']) || !empty($row['is_shu_lalu']);
                    $lvl = $row['level'] ?? 2;
                    $isParent = !empty($row['is_parent']);
                    $isLast = !empty($row['is_last_in_group']);
                    $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                @endphp
                <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                    <td class="{{ ($isParent || $isShu) ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                    <td class="{{ ($isParent || $isShu) ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                    @if($isParent && !$isShu)
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['curr']) }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td colspan="2" class="text-right">JUMLAH PASIVA</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['curr']) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 62%; background: transparent !important;"></td>
                <td style="border: none !important; width: 38%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    <div style="page-break-before: always;"></div>

    @include('partials.report-block-header', ['title' => 'LABA RUGI TAHUN BERJALAN', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <table class="report-table report-table-striped" style="margin-top: 5px;">
        <thead>
            <tr>
                <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
            </tr>
            <tr>
                <th style="width:14%" class="text-right">DEBIT</th>
                <th style="width:14%" class="text-right">KREDIT</th>
            </tr>
        </thead>
        <tbody>
            <tr class="section-header-row">
                <td colspan="6">PENDAPATAN</td>
            </tr>
            @foreach($revenue as $row)
                @php
                    $lvl = $row['level'] ?? 2;
                    $isParent = !empty($row['is_parent']);
                    $hasDetail = $orientation === 'portrait' && !empty($row['detail']);
                    $isLast = !empty($row['is_last_in_group']) && !$hasDetail;
                    $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                @endphp
                <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                    <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                    <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                    @if($isParent || $hasDetail)
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr']) }}</td>
                    @endif
                </tr>
                @if($hasDetail)
                    @foreach($row['detail'] as $detailIndex => $d)
                    @php
                        $isLastDetail = !empty($row['is_last_in_group']) && ($detailIndex === count($row['detail']) - 1);
                    @endphp
                    <tr class="{{ $isLastDetail ? 'group-last-row' : '' }}">
                        <td class="code-child"></td>
                        <td class="name-child" style="padding-left: 18px !important;">Laba Penjualan {{ $d['kategori'] }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">0</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($d['curr'] - $d['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($d['curr']) }}</td>
                    </tr>
                    @endforeach
                @endif
            @endforeach
            <tr class="total-row">
                <td colspan="2" class="text-right">JUMLAH PENDAPATAN</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['curr']) }}</td>
            </tr>

            <tr class="section-header-row">
                <td colspan="6">BIAYA-BIAYA</td>
            </tr>
            @foreach($expense as $row)
                @php
                    $lvl = $row['level'] ?? 2;
                    $isParent = !empty($row['is_parent']);
                    $isLast = !empty($row['is_last_in_group']);
                    $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                @endphp
                <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                    <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                    <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                    @if($isParent)
                        <td></td>
                        <td></td>
                        <td></td>
                        <td></td>
                    @else
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev']) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                        <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr']) }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="total-row">
                <td colspan="2" class="text-right">JUMLAH BIAYA-BIAYA</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['prev']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['debit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['credit'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['curr']) }}</td>
            </tr>

            <tr class="grand-total-row">
                <td colspan="2" class="text-right">S.H.U TAHUN BERJALAN</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['prev_berjalan']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['debit_berjalan'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['credit_berjalan'] ?? 0) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['curr_berjalan']) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 62%; background: transparent !important;"></td>
                <td style="border: none !important; width: 38%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    @if(!empty($omset_comparison['rows']))
    <div style="page-break-before: always;"></div>

    @include('partials.report-block-header', ['title' => 'RINGKASAN OMSET & PERPUTARAN BARANG', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <table class="report-table report-table-striped" style="margin-top: 5px;">
        <thead>
            <tr>
                <th rowspan="2" style="width:5%; vertical-align:middle;" class="text-center">NO</th>
                <th rowspan="2" style="width:29%; vertical-align:middle;">KATEGORI BARANG</th>
                <th colspan="3" class="text-center" style="border-bottom: 1px solid #10b981;">{{ strtoupper($prev_label) }}</th>
                <th colspan="3" class="text-center" style="border-bottom: 1px solid #10b981;">{{ strtoupper($curr_label) }}</th>
            </tr>
            <tr>
                <th style="width:11%" class="text-right">OMSET</th>
                <th style="width:11%" class="text-right">HPP</th>
                <th style="width:11%" class="text-right">PROFIT</th>
                <th style="width:11%" class="text-right">OMSET</th>
                <th style="width:11%" class="text-right">HPP</th>
                <th style="width:11%" class="text-right">PROFIT</th>
            </tr>
        </thead>
        <tbody>
            @foreach($omset_comparison['rows'] as $idx => $oc)
                <tr>
                    <td class="text-center code-child">{{ $idx + 1 }}</td>
                    <td class="nowrap name-child">{{ $oc['kategori'] }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_omset']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_hpp']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_profit']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_omset']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_hpp']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_profit']) }}</td>
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td colspan="2" class="text-right">TOTAL</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_omset']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_hpp']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_profit']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_omset']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_hpp']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_profit']) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 62%; background: transparent !important;"></td>
                <td style="border: none !important; width: 38%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>
    @endif

@else

    {{-- Landscape: 1 table per page, split into 2 sections side by side (left col fills first) --}}

    @include('partials.report-block-header', ['title' => 'NERACA', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <div style="width:50%; float:left; padding-right:8px; box-sizing:border-box;">
        <table class="report-table report-table-striped" style="margin-top: 5px;">
                    <thead>
                        <tr>
                            <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                            <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                            <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
                        </tr>
                        <tr>
                            <th style="width:14%" class="text-right">DEBIT</th>
                            <th style="width:14%" class="text-right">KREDIT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="section-header-row">
                            <td colspan="6">AKTIVA</td>
                        </tr>
                        @foreach($assets as $row)
                            @php
                                $isContra = ($row['saldo_normal'] ?? '') === 'kredit';
                                $lvl = $row['level'] ?? 2;
                                $isParent = !empty($row['is_parent']);
                                $isLast = !empty($row['is_last_in_group']);
                                $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                            @endphp
                            <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                                <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                                <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                                @if($isParent)
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                @else
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev'] == 0 ? 0 : ($isContra ? -$row['prev'] : $row['prev'])) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr'] == 0 ? 0 : ($isContra ? -$row['curr'] : $row['curr'])) }}</td>
                                @endif
                            </tr>
                        @endforeach
                        <tr class="total-row">
                            <td colspan="2" class="text-right">JUMLAH AKTIVA</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_assets['curr']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div style="width:50%; float:left; padding-left:8px; box-sizing:border-box;">
                <table class="report-table report-table-striped" style="margin-top: 5px;">
                    <thead>
                        <tr>
                            <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                            <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                            <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
                        </tr>
                        <tr>
                            <th style="width:14%" class="text-right">DEBIT</th>
                            <th style="width:14%" class="text-right">KREDIT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="section-header-row">
                            <td colspan="6">PASIVA</td>
                        </tr>
                        @foreach($pasiva as $row)
                            @php
                                $isShu = !empty($row['is_shu']) || !empty($row['is_shu_lalu']);
                                $lvl = $row['level'] ?? 2;
                                $isParent = !empty($row['is_parent']);
                                $isLast = !empty($row['is_last_in_group']);
                                $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                            @endphp
                            <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                                <td class="{{ ($isParent || $isShu) ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                                <td class="{{ ($isParent || $isShu) ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                                @if($isParent && !$isShu)
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                @else
                                    <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['prev']) }}</td>
                                    <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['debit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['credit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap {{ ($isParent || $isShu) ? 'val-parent' : 'val-child' }}">{{ $formatNum($row['curr']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                        <tr class="grand-total-row">
                            <td colspan="2" class="text-right">JUMLAH PASIVA</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_pasiva['curr']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
    </div>
    <div style="clear:both;"></div>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 70%; background: transparent !important;"></td>
                <td style="border: none !important; width: 30%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    <div style="page-break-before: always;"></div>

    @include('partials.report-block-header', ['title' => 'LABA RUGI TAHUN BERJALAN', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <div style="width:50%; float:left; padding-right:8px; box-sizing:border-box;">
        <table class="report-table report-table-striped" style="margin-top: 5px;">
                    <thead>
                        <tr>
                            <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                            <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                            <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
                        </tr>
                        <tr>
                            <th style="width:14%" class="text-right">DEBIT</th>
                            <th style="width:14%" class="text-right">KREDIT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="section-header-row">
                            <td colspan="6">PENDAPATAN</td>
                        </tr>
                        @foreach($revenue as $row)
                            @php
                                $lvl = $row['level'] ?? 2;
                                $isParent = !empty($row['is_parent']);
                                $isLast = !empty($row['is_last_in_group']);
                                $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                            @endphp
                            <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                                <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                                <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                                @if($isParent)
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                @else
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev']) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                        <tr class="total-row">
                            <td colspan="2" class="text-right">JUMLAH PENDAPATAN</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_revenue['curr']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div style="width:50%; float:left; padding-left:8px; box-sizing:border-box;">
                <table class="report-table report-table-striped" style="margin-top: 5px;">
                    <thead>
                        <tr>
                            <th rowspan="2" style="width:11%; vertical-align:middle;">KODE</th>
                            <th rowspan="2" style="width:33%; vertical-align:middle;">NAMA REKENING</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AWAL<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $prev_date ?? $prev_label }}</span></th>
                            <th colspan="2" style="width:28%;" class="text-center">MUTASI S/D HARI INI</th>
                            <th rowspan="2" style="width:14%; vertical-align:middle;" class="text-right">SALDO AKHIR<br><span style="font-weight:normal; font-size:7.5px;">Per {{ $curr_date ?? $curr_label }}</span></th>
                        </tr>
                        <tr>
                            <th style="width:14%" class="text-right">DEBIT</th>
                            <th style="width:14%" class="text-right">KREDIT</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="section-header-row">
                            <td colspan="6">BIAYA-BIAYA</td>
                        </tr>
                        @foreach($expense as $row)
                            @php
                                $lvl = $row['level'] ?? 2;
                                $isParent = !empty($row['is_parent']);
                                $isLast = !empty($row['is_last_in_group']);
                                $indentPx = $lvl > 2 ? (($lvl - 2) * 10 + 8) : 8;
                            @endphp
                            <tr class="{{ $isLast ? 'group-last-row' : '' }}">
                                <td class="{{ $isParent ? 'code-parent' : 'code-child' }}">{{ $row['kode'] }}</td>
                                <td class="{{ $isParent ? 'name-parent' : 'name-child' }}" style="padding-left: {{ $indentPx }}px !important;">{{ $row['nama'] }}</td>
                                @if($isParent)
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                @else
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['prev']) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['debit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['credit'] ?? 0) }}</td>
                                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($row['curr']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                        <tr class="total-row">
                            <td colspan="2" class="text-right">JUMLAH BIAYA-BIAYA</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['prev']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['debit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['credit'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($total_expense['curr']) }}</td>
                        </tr>

                        <tr class="grand-total-row">
                            <td colspan="2" class="text-right">S.H.U TAHUN BERJALAN</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['prev_berjalan']) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['debit_berjalan'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['credit_berjalan'] ?? 0) }}</td>
                            <td class="text-right tabular-nums nowrap">{{ $formatNum($shu['curr_berjalan']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
    </div>
    <div style="clear:both;"></div>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 70%; background: transparent !important;"></td>
                <td style="border: none !important; width: 30%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    @if(!empty($omset_comparison['rows']))
    <div style="page-break-before: always;"></div>

    @include('partials.report-block-header', ['title' => 'RINGKASAN OMSET & PERPUTARAN BARANG', 'subtitle' => 'Dinyatakan dalam Rupiah (IDR)'])

    <table class="report-table report-table-striped" style="margin-top: 5px;">
        <thead>
            <tr>
                <th rowspan="2" style="width:5%; vertical-align:middle;" class="text-center">NO</th>
                <th rowspan="2" style="width:29%; vertical-align:middle;">KATEGORI BARANG</th>
                <th colspan="3" class="text-center" style="border-bottom: 1px solid #10b981;">{{ strtoupper($prev_label) }}</th>
                <th colspan="3" class="text-center" style="border-bottom: 1px solid #10b981;">{{ strtoupper($curr_label) }}</th>
            </tr>
            <tr>
                <th style="width:11%" class="text-right">OMSET</th>
                <th style="width:11%" class="text-right">HPP</th>
                <th style="width:11%" class="text-right">PROFIT</th>
                <th style="width:11%" class="text-right">OMSET</th>
                <th style="width:11%" class="text-right">HPP</th>
                <th style="width:11%" class="text-right">PROFIT</th>
            </tr>
        </thead>
        <tbody>
            @foreach($omset_comparison['rows'] as $idx => $oc)
                <tr>
                    <td class="text-center code-child">{{ $idx + 1 }}</td>
                    <td class="nowrap name-child">{{ $oc['kategori'] }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_omset']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_hpp']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['prev_profit']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_omset']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_hpp']) }}</td>
                    <td class="text-right tabular-nums nowrap val-child">{{ $formatNum($oc['curr_profit']) }}</td>
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td colspan="2" class="text-right">TOTAL</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_omset']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_hpp']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['prev_profit']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_omset']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_hpp']) }}</td>
                <td class="text-right tabular-nums nowrap">{{ $formatNum($omset_comparison['totals']['curr_profit']) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signature-section">
        <table style="width: 100%; border: none; border-collapse: collapse;">
            <tr>
                <td style="border: none !important; width: 70%; background: transparent !important;"></td>
                <td style="border: none !important; width: 30%; padding: 0 !important; background: transparent !important;">
                    <div style="text-align: right; font-size: 8px; color: #334155; margin-bottom: 2px;">
                        Tgl Cetak: {{ now()->format('d/m/Y H:i') }}
                    </div>
                    <table class="signature-table">
                        <thead>
                            <tr>
                                <th>Dibuat</th>
                                <th>Diperiksa</th>
                                <th>Disetujui</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                                <td>&nbsp;</td>
                            </tr>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
    </div>
    @endif

@endif

@endsection
