<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>@yield('title')</title>
    <style>
        @page {
            size: {{ $pageSize }};
            margin: 15mm 10mm 15mm 10mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background-color: #ffffff;
            color: #111827;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 11px;
            line-height: 1.4;
        }

        /* Floating print toolbar */
        .print-toolbar {
            position: sticky;
            top: 0;
            left: 0;
            right: 0;
            background-color: #1f2937;
            color: #ffffff;
            padding: 10px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);
            z-index: 1000;
            font-family: sans-serif;
        }

        .print-toolbar h2 {
            margin: 0;
            font-size: 14px;
            font-weight: 500;
        }

        .print-toolbar-buttons {
            display: flex;
            gap: 10px;
        }

        .btn {
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 600;
            border-radius: 4px;
            cursor: pointer;
            border: 1px solid transparent;
        }

        .btn-primary {
            background-color: #3b82f6;
            color: #ffffff;
            border-color: #2563eb;
        }

        .btn-primary:hover {
            background-color: #2563eb;
        }

        .btn-secondary {
            background-color: #4b5563;
            color: #ffffff;
            border-color: #374151;
        }

        .btn-secondary:hover {
            background-color: #374151;
        }

        /* Report Header */
        .report-header {
            margin-bottom: 20px;
            padding-top: 15px;
        }

        .company-name {
            font-size: 16px;
            font-weight: 700;
            text-transform: uppercase;
            margin-bottom: 2px;
        }

        .company-address {
            font-size: 10px;
            color: #4b5563;
            margin-bottom: 10px;
        }

        .report-title {
            font-size: 14px;
            font-weight: 700;
            text-transform: uppercase;
            border-top: 1px solid #111827;
            border-bottom: 1px solid #111827;
            padding: 6px 0;
            margin-top: 15px;
            text-align: center;
        }

        .report-meta {
            display: flex;
            justify-content: space-between;
            margin-top: 8px;
            font-size: 10px;
            color: #374151;
        }

        /* Data Table */
        .report-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }

        .report-table th {
            border-top: 1px solid #111827;
            border-bottom: 1px solid #111827;
            padding: 6px 4px;
            font-weight: 700;
            text-align: left;
            background-color: #f9fafb;
        }

        .report-table td {
            border-bottom: 1px dashed #d1d5db;
            padding: 6px 4px;
            vertical-align: top;
        }

        .report-table tr.total-row td {
            border-top: 1px solid #111827;
            border-bottom: 3px double #111827;
            font-weight: 700;
            background-color: #f9fafb;
        }

        /* Alignments */
        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .text-red {
            color: #dc2626;
        }

        /* Hide in printing */
        @media print {
            .no-print {
                display: none !important;
            }
            @page {
                margin: 15mm 10mm 15mm 10mm;
            }
        }
    </style>
</head>
<body>
    <div class="print-toolbar no-print">
        <h2>Pratinjau Cetak Laporan</h2>
        <div class="print-toolbar-buttons">
            <button class="btn btn-primary" onclick="window.print()">Cetak (Print)</button>
            <button class="btn btn-secondary" onclick="window.close()">Tutup (Close)</button>
        </div>
    </div>
    
    <div style="padding: 10px;">
        @yield('content')
    </div>
</body>
</html>
