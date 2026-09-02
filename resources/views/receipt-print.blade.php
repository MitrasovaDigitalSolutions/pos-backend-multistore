<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Struk {{ $sale->nomor_transaksi }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background: #ffffff;
            color: #000000;
            font-family: "Lucida Console", monospace;
            font-size: 11pt;
        }

        .receipt {
            margin: 0 auto;
        }

        .left {
            text-align: left;
        }

        .center {
            text-align: center;
        }

        .right {
            text-align: right;
        }

        .bold {
            font-weight: 700;
        }

        .store-name {
            font-size: 12pt;
            font-weight: 700;
            margin-bottom: 2px;
        }
        .store-address {
            width: 450px;
            text-wrap: wrap;
            margin-bottom : 25px
        }

        .header{
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
        }

        .HeaderTrxMember{
            display: flex;
            justify-content: space-between;
        }

        .divider {
            border-top: 1px dashed #000;
            margin: 7px 0;
        }

        .row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }

        .label {
            flex: 1;
        }

        .value {
            text-align: right;
            white-space: nowrap;
        }

        .price {
            white-space: nowrap;
            word-break: break-all;
        }

        .meta-row {
            display: flex;
            gap: 4px;
        }

        .meta-label {
            width: 72px;
            flex: 0 0 72px;
        }

        .meta-separator {
            width: 6px;
            flex: 0 0 6px;
        }

        .meta-value {
            flex: 1;
            word-break: break-word;
        }

        .payment-note {
            margin-top: 4px;
        }

        .footer {
            margin-top: 10px;
            text-align: left;
        }

        .no-print {
            margin: 12px auto;
            width: 80mm;
            display: flex;
            gap: 8px;
            justify-content: center;
            font-family: Arial, sans-serif;
        }

        .mb {
            margin-bottom : 20px
        }

        .no-print button {
            border: 1px solid #111827;
            background: #111827;
            color: #ffffff;
            padding: 8px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 11pt;
        }

        .no-print button.secondary {
            background: #ffffff;
            color: #111827;
        }

        @media print {
            body {
                margin: 0;
                padding: 0;
            }

            .receipt {
                width: 100%;
                padding: 5mm;
            }

            .no-print {
                display: none;
            }

            body {
                width: auto;
                margin: 0;
                font-size: 11pt;
            }

            table {
                width: 100%;
                page-break-inside: auto;
                font-size: 11pt !important;
            }

            table td, table th {
                white-space: normal !important;
            }

            th, td {
                padding: 2px 4px !important;
            }

            tr {
                page-break-inside: avoid;
            }

            .store-address {
                width: 450px;
                margin-bottom : 30px
            }

            .divider, hr {
                margin: 4px 0 !important;
            }
        }
    </style>
</head>
<body>
@php
    $formatCurrency = static fn ($amount) => number_format((int) $amount, 0, ',', '.');
    $storeName = $app_setting['app_name'] ?? 'Mitrasova POS';
    $storeAddress = $app_setting['app_address'] ?? '';
    $storePhone = $app_setting['app_phone'] ?? '';

    $totalBayar = $sale->subtotal;
    $hutang = $sale->debt_amount;
    $display = $totalBayar - $hutang;

    $paymentMethodLabels = [
        'cash' => 'Tunai',
        'card' => 'Kartu',
        'split' => 'Split',
    ];

    $paymentMethod = $paymentMethodLabels[$sale->metode_pembayaran] ?? ucfirst((string) $sale->metode_pembayaran);
@endphp

<div class="receipt">
    <div class="left w-100%">
        <div class="header">
            <div class="store-name">{{ $storeName }}</div>
            <div style="margin-left: auto;">
                <span>FAKTUR PENJUALAN KREDIT</span>
            </div>
        </div>
        <div class="store-address">
                @if($storeAddress)
                    <div>{{ $storeAddress }}</div>
                @endif
            </div>
    </div>

    <div class="HeaderTrxMember">
        <div>
            <div class="meta-row">
                <div class="meta-label">Tanggal</div>
                <div class="meta-separator">:</div>
                <div class="meta-value">{{ optional($sale->created_at)->format('d/m/Y H:i') }}</div>
            </div>
            <div class="meta-row">
                <div class="meta-label">Kasir</div>
                <div class="meta-separator">:</div>
                <div class="meta-value">{{ $sale->user->name ?? '-' }}</div>
            </div>
            <div class="meta-row" style="justify-content: space-between;">
                <div style="display: flex; gap: 4px; flex: 1;">
                    <div class="meta-label">No. Trx</div>
                    <div class="meta-separator">:</div>
                    <div class="meta-value">{{ $sale->nomor_transaksi }}</div>
                </div>
                @if($sale->nama_transaksi)
                    <div style="text-align: right; white-space: nowrap; font-weight: 700;">{{ $sale->nama_transaksi }}</div>
                @endif
            </div>
        </div>
        <div>
            <div>Kepada Yth.</div>
            <div>{{ $sale->member->nama ?? '-' }}</div>
        </div>
    </div>
    
    

    <hr style="border: none; border-top: 1px dashed #000; margin: 7px 0;">
    <hr style="border: none; border-top: 1px dashed #000; margin: 7px 0;">

    <table style="width: 100%; border-collapse: collapse; font-family: Lucida Console, monospace; font-size: 11pt;">
        <thead>
            <tr>
                <th style="text-align: center; width: 3%;padding-left:5px;">QTY</th>
                <th style="text-align: center; width: 5%;padding-left:10px;">Sat</th>
                <th style="text-align: left; width: 52%;padding-left:10px;">Kode/Nama Barang</th>
                <th style="text-align: right; width: 15%;">Harga</th>
                <th style="text-align: right; width: 25%;">Subtotal</th>
            </tr>
            <tr><td colspan="5" style="padding: 0;"><hr style="border: none; border-top: 1px dashed #000; margin: 7px 0;"></td></tr>
        </thead>
        <tbody>
            @foreach($sale->items as $item)
                <tr>
                    <td style="text-align: center;border:none; border-right: 1px dashed #000;padding-left:10px;">{{ $item->kuantitas }}</td>
                    <td style="text-align: center;border:none; border-right: 1px dashed #000;padding-left:10px;padding-right:10px">PCS</td>
                    <td style="word-break: break-word; padding-left:10px;">{{ $item->nama_produk }}</td>
                    <td style="text-align: right; white-space: nowrap;">{{ $formatCurrency($item->harga_satuan) }}</td>
                    <td style="text-align: right; white-space: nowrap;">{{ $formatCurrency($item->subtotal) }}</td>
                </tr>
            @endforeach
                <tr><td colspan="5" style="padding: 0;"><hr style="border: none; border-top: 1px dashed #000; margin: 7px 0 3px 0;"></td></tr>
                <tr>
                    <td colspan="3" rowspan="4">Terima kasih !!! Telah Percaya pada kami <br> Silahkan Datang Kembali</td>
                    <td style="text-align: right; white-space: nowrap;">Jumlah</td>
                    <td style="text-align: right; white-space: nowrap;">Rp. {{ $formatCurrency($sale->subtotal) }}</td>
                </tr>
            
                <tr>
                    <td style="text-align: right; white-space: nowrap;">Diskon</td>
                    <td style="text-align: right; white-space: nowrap;">Rp. 
                        @if($sale->diskon != 0)
                            {{ $formatCurrency($sale->diskon) }}
                        @else 
                            0
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="text-align: right; white-space: nowrap;">
                        @if($sale->metode_pembayaran === "debt")
                            Bayar
                        @else
                            Tunai
                        @endif
                    </td>
                    <td style="text-align: right; white-space: nowrap;">Rp. 
                        @if($sale->metode_pembayaran === "debt")
                            {{ $formatCurrency($display) }}
                        @else
                            {{ $formatCurrency($sale->nominal_bayar) }}
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="text-align: right; white-space: nowrap;border-bottom: 1px dashed #000; margin: 7px 0 3px 0;">
                        @if($sale->metode_pembayaran === "debt")
                            Kurang
                        @else
                            Kembali
                        @endif
                    </td>
                    <td style="text-align: right; white-space: nowrap;border-bottom: 1px dashed #000; margin: 7px 0 3px 0;">Rp. 
                        @if($sale->metode_pembayaran === "debt")
                            {{ $formatCurrency($sale->debt_amount) }}
                        @else
                            {{ $formatCurrency($sale->kembalian) }}
                        @endif
                    </td>
                </tr>
                <tr>
                    <td colspan="3"></td>
                    <td style="text-align: right; white-space: nowrap;border-bottom: 1px dashed #000; margin: 7px 0 3px 0;"></td>
                    <td style="text-align: right; white-space: nowrap;border-bottom: 1px dashed #000; margin: 7px 0 3px 0;"></td>
                </tr>
        </tbody>
    </table>
</div>

<script>
    window.onload = function () {
        window.print();
    };
</script>
</body>
</html>