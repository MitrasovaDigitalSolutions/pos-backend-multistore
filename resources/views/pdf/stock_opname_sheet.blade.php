<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Formulir Stock Opname</title>
    <style>
        @page {
            margin: 10mm 10mm 12mm 10mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 9pt;
            color: #000;
            margin: 0;
            padding: 0;
            line-height: 1.2;
        }

        .category-block {
            page-break-after: always;
        }

        .category-block:last-child {
            page-break-after: avoid;
        }

        .header {
            margin-bottom: 8px;
            border-bottom: 1px solid #000;
            padding-bottom: 4px;
        }

        .header table {
            width: 100%;
            border-collapse: collapse;
        }

        .title {
            font-size: 14pt;
            font-weight: bold;
            text-transform: uppercase;
        }

        .category-title {
            font-size: 12pt;
            font-weight: bold;
            margin-top: 4px;
        }

        .meta {
            text-align: right;
            font-size: 8pt;
        }

        table.data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 5px;
        }

        table.data-table th, 
        table.data-table td {
            border: 1px solid #333;
            padding: 4px 6px;
            font-size: 8.5pt;
        }

        table.data-table th {
            background-color: #f0f0f0;
            font-weight: bold;
            text-align: left;
        }

        .text-center {
            text-align: center;
        }

        .text-right {
            text-align: right;
        }

        .sign-table {
            width: 100%;
            margin-top: 15px;
            border-collapse: collapse;
            font-size: 8.5pt;
        }

        .sign-table td {
            border: none;
            padding: 2px;
        }
    </style>
</head>
<body>
    @foreach ($categories as $cat)
        @if ($cat['products']->isNotEmpty())
            <div class="category-block">
                <div class="header">
                    <table>
                        <tr>
                            <td>
                                <div class="title">LEMBAR PENGISIAN STOK OPNAME</div>
                                <div class="category-title">KATEGORI: {{ strtoupper($cat['name']) }}</div>
                            </td>
                            <td class="meta">
                                <div>Tanggal: {{ $date }}</div>
                                <div>Total Item: {{ $cat['products']->count() }}</div>
                            </td>
                        </tr>
                    </table>
                </div>

                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 5%;" class="text-center">No</th>
                            <th style="width: 20%;">Barcode</th>
                            <th style="width: 40%;">Nama Produk / Merek</th>
                            <th style="width: 12%;" class="text-right">Stok Sistem</th>
                            <th style="width: 13%;" class="text-center">Fisik</th>
                            <th style="width: 10%;" class="text-center">Cek</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cat['products'] as $index => $product)
                            <tr>
                                <td class="text-center">{{ $index + 1 }}</td>
                                <td>{{ $product->barcode ?: '-' }}</td>
                                <td>
                                    <strong>{{ $product->nama }}</strong>
                                    @if($product->merek)
                                        <br><small style="color: #444;">Merek: {{ $product->merek }}</small>
                                    @endif
                                </td>
                                <td class="text-right">{{ (float) $product->stok }}</td>
                                <td></td>
                                <td></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <table class="sign-table">
                    <tr>
                        <td style="width: 70%;">
                            <small><em>* Catat stok fisik sebenarnya pada kolom "Fisik". Beri tanda centang jika sesuai.</em></small>
                        </td>
                        <td style="width: 30%; text-align: right;">
                            Petugas: ___________________
                        </td>
                    </tr>
                </table>
            </div>
        @endif
    @endforeach
</body>
</html>
