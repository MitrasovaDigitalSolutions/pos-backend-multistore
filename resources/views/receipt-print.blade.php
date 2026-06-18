<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Struk {{ $sale->nomor_transaksi }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <style>
        @page {
            size: 80mm auto;
            margin: 0;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background: #ffffff;
            color: #000000;
            font-family: "Courier New", Courier, monospace;
            font-size: 11px;
            line-height: 1.35;
        }

        .receipt {
            width: 80mm;
            max-width: 80mm;
            padding: 10px 8px;
            margin: 0 auto;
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
            font-size: 14px;
            font-weight: 700;
            text-transform: uppercase;
            margin-bottom: 2px;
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

        .item {
            margin-bottom: 5px;
        }

        .item-name {
            font-weight: 700;
            word-break: break-word;
        }

        .item-detail {
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }

        .payment-note {
            margin-top: 4px;
        }

        .footer {
            margin-top: 10px;
            text-align: center;
        }

        .no-print {
            margin: 12px auto;
            width: 80mm;
            display: flex;
            gap: 8px;
            justify-content: center;
            font-family: Arial, sans-serif;
        }

        .no-print button {
            border: 1px solid #111827;
            background: #111827;
            color: #ffffff;
            padding: 8px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
        }

        .no-print button.secondary {
            background: #ffffff;
            color: #111827;
        }

        @media print {
            .no-print {
                display: none;
            }

            body {
                width: 80mm;
            }

            .receipt {
                margin: 0;
            }
        }
    </style>
</head>
<body>
@php
    $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
    $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
    $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
    $storePhone = config('app.store_phone', env('STORE_PHONE'));

    $paymentMethodLabels = [
        'cash' => 'Tunai',
        'card' => 'Kartu',
        'split' => 'Split',
    ];

    $paymentMethod = $paymentMethodLabels[$sale->metode_pembayaran] ?? ucfirst((string) $sale->metode_pembayaran);
@endphp

<div class="receipt">
    <div class="center">
        <div class="store-name">{{ $storeName }}</div>
        @if($storeAddress)
            <div>{{ $storeAddress }}</div>
        @endif
        @if($storePhone)
            <div>Telp: {{ $storePhone }}</div>
        @endif
    </div>

    <div class="divider"></div>

    <div class="meta-row">
        <div class="meta-label">No. Struk</div>
        <div class="meta-separator">:</div>
        <div class="meta-value">{{ $sale->nomor_transaksi }}</div>
    </div>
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
    <div class="meta-row">
        <div class="meta-label">Status</div>
        <div class="meta-separator">:</div>
        <div class="meta-value">{{ strtoupper((string) $sale->status) }}</div>
    </div>

    <div class="divider"></div>

    @foreach($sale->items as $item)
        <div class="item">
            <div class="item-name">{{ $item->nama_produk }}</div>
            @if($item->barcode)
                <div>Barcode: {{ $item->barcode }}</div>
            @endif
            <div class="item-detail">
                <div>{{ $item->kuantitas }} x {{ $formatCurrency($item->harga_satuan) }}</div>
                <div>{{ $formatCurrency($item->subtotal) }}</div>
            </div>
            @if((int) $item->diskon_item > 0)
                <div class="item-detail">
                    <div>Diskon Item</div>
                    <div>-{{ $formatCurrency($item->diskon_item) }}</div>
                </div>
            @endif
        </div>
    @endforeach

    <div class="divider"></div>

    <div class="row">
        <div class="label">Subtotal</div>
        <div class="value">{{ $formatCurrency($sale->subtotal) }}</div>
    </div>
    <div class="row">
        <div class="label">Diskon</div>
        <div class="value">-{{ $formatCurrency($sale->diskon) }}</div>
    </div>
    <div class="row">
        <div class="label">Pajak</div>
        <div class="value">{{ $formatCurrency($sale->pajak) }}</div>
    </div>

    <div class="divider"></div>

    <div class="row bold">
        <div class="label">TOTAL</div>
        <div class="value">{{ $formatCurrency($sale->total) }}</div>
    </div>
    <div class="row">
        <div class="label">Metode</div>
        <div class="value">{{ $paymentMethod }}</div>
    </div>

    @if($sale->metode_pembayaran === 'split')
        <div class="row">
            <div class="label">Tunai</div>
            <div class="value">{{ $formatCurrency($sale->cash_amount) }}</div>
        </div>
        <div class="row">
            <div class="label">Kartu</div>
            <div class="value">{{ $formatCurrency($sale->card_amount) }}</div>
        </div>
    @endif

    <div class="row">
        <div class="label">Bayar</div>
        <div class="value">{{ $formatCurrency($sale->nominal_bayar) }}</div>
    </div>
    <div class="row">
        <div class="label">Kembali</div>
        <div class="value">{{ $formatCurrency($sale->kembalian) }}</div>
    </div>

    @if(in_array($sale->metode_pembayaran, ['card', 'split'], true))
        <div class="payment-note">
            @if($sale->jenis_kartu)
                <div>Jenis Kartu: {{ strtoupper($sale->jenis_kartu) }}</div>
            @endif
            @if($sale->nomor_kartu_akhir)
                <div>No. Kartu: **** **** **** {{ $sale->nomor_kartu_akhir }}</div>
            @endif
            @if($sale->referensi_edc)
                <div>Ref EDC: {{ $sale->referensi_edc }}</div>
            @endif
        </div>
    @endif

    @if($sale->status === 'void')
        <div class="divider"></div>
        <div class="center bold">TRANSAKSI VOID</div>
        @if($sale->catatan_void)
            <div class="center">{{ $sale->catatan_void }}</div>
        @endif
    @endif

    <div class="divider"></div>

    <div class="footer">
        <div>Terima kasih atas kunjungan Anda</div>
        <div>Barang yang sudah dibeli</div>
        <div>tidak dapat dikembalikan</div>
    </div>
</div>

<div class="no-print">
    <button type="button" onclick="window.print()">Cetak Struk</button>
    <button type="button" class="secondary" onclick="window.close()">Tutup</button>
</div>

<script>
    window.addEventListener('load', function () {
        const params = new URLSearchParams(window.location.search);
        if (params.get('auto_print') === '1') {
            window.print();
        }
    });
</script>
</body>
</html>