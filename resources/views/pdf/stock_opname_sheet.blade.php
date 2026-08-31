<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Lembar Stok Opname</title>
    <style>
        @page {
            margin: 5mm 7mm 5mm 7mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Courier New', Courier, monospace, 'Lucida Console';
            font-size: 7pt;
            color: #000;
            margin: 0;
            padding: 0;
            line-height: 1.1;
        }

        .page-block {
            page-break-after: always;
        }

        .page-block:last-child {
            page-break-after: avoid;
        }

        .header-container {
            margin-bottom: 3px;
            border-bottom: 1.2px solid #000;
            padding-bottom: 2px;
        }

        .header-table {
            width: 100%;
            border-collapse: collapse;
        }

        .title {
            font-size: 9.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .meta {
            text-align: right;
            font-size: 7pt;
            letter-spacing: 0.25px;
        }

        table.data-table {
            width: 100%;
            border-collapse: collapse;
        }

        table.data-table th, 
        table.data-table td {
            border: 0.5px solid #333;
            padding: 1.2px 3px;
            font-size: 6.5pt;
        }

        table.data-table th {
            background-color: #f3f4f6;
            font-weight: bold;
            text-align: left;
            font-size: 6.5pt;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .barcode-text {
            font-size: 6.5pt;
            color: #000;
            letter-spacing: 0.25px;
        }

        .product-name {
            font-size: 7pt;
            font-weight: bold;
            color: #000;
            text-transform: uppercase;
            letter-spacing: 0.2px;
        }

        .category-text {
            font-size: 6.5pt;
            color: #000;
            text-transform: uppercase;
        }

        .text-center {
            text-align: center;
        }

        .text-right {
            text-align: right;
        }
    </style>
</head>
<body>
    @php
        $chunks = $products->chunk(80);
        $totalPages = $chunks->count();
    @endphp

    @foreach ($chunks as $pageIndex => $chunk)
        <div class="page-block">
            <div class="header-container">
                <table class="header-table">
                    <tr>
                        <td>
                            <div class="title">LEMBAR PENGISIAN STOK OPNAME</div>
                        </td>
                        <td class="meta">
                            <strong>TANGGAL:</strong> {{ $date }} &nbsp;|&nbsp; 
                            <strong>TOTAL:</strong> {{ $totalProducts }} ITEM &nbsp;|&nbsp; 
                            <strong>HAL:</strong> {{ $pageIndex + 1 }}/{{ $totalPages }}
                        </td>
                    </tr>
                </table>
            </div>

            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 5%;" class="text-center">NO</th>
                        <th style="width: 18%;">KATEGORI</th>
                        <th style="width: 18%;">BARCODE</th>
                        <th style="width: 37%;">NAMA PRODUK</th>
                        <th style="width: 10%;" class="text-right">SISTEM</th>
                        <th style="width: 12%;" class="text-center">FISIK</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($chunk as $offset => $product)
                        <tr>
                            <td class="text-center">{{ ($pageIndex * 80) + $loop->iteration }}</td>
                            <td class="category-text">{{ $product->category_nama ?: 'TANPA KATEGORI' }}</td>
                            <td class="barcode-text">{{ $product->barcode ?: '-' }}</td>
                            <td>
                                <div class="product-name">{{ $product->nama }}</div>
                            </td>
                            <td class="text-right">{{ (float) ($product->stok ?? 0) }}</td>
                            <td class="text-center"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach
</body>
</html>
