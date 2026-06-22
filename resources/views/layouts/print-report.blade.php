<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>@yield('title')</title>
    <!-- Premium Google Fonts: DM Sans to match frontend -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700;800&display=swap" rel="stylesheet">
    <style>
        @page {
            margin: 15mm 10mm 15mm 10mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            background-color: #ffffff;
            color: #061c11;
            font-family: 'DM Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 10px;
            line-height: 1.4;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        /* Floating print toolbar */
        .print-toolbar {
            position: sticky;
            top: 0;
            left: 0;
            right: 0;
            background-color: rgba(6, 28, 17, 0.95);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            color: #ffffff;
            padding: 12px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.1);
            z-index: 1000;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        }

        .print-toolbar h2 {
            margin: 0;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: -0.01em;
            color: #a7f3d0;
        }

        .print-toolbar-buttons {
            display: flex;
            gap: 10px;
        }

        .btn {
            padding: 6px 16px;
            font-size: 11px;
            font-weight: 600;
            border-radius: 6px;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.15s ease;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .btn-primary {
            background-color: #059669;
            color: #ffffff;
            border-color: #047857;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
        }

        .btn-primary:hover {
            background-color: #047857;
        }

        .btn-secondary {
            background-color: #0c2016;
            color: #ecfdf5;
            border-color: rgba(16, 185, 129, 0.15);
        }

        .btn-secondary:hover {
            background-color: #0d2217;
        }

        /* PDF Layout Header Table */
        .report-header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid #059669;
            margin-bottom: 20px;
        }

        .report-header-table td {
            border: none !important;
            padding: 0 0 16px 0 !important;
            vertical-align: bottom;
            background-color: transparent !important;
        }

        .report-header-table .company-info-cell {
            text-align: left;
        }

        .report-header-table .report-info-cell {
            text-align: right;
        }

        .company-name {
            font-size: 18px;
            font-weight: 800;
            color: #061c11;
            letter-spacing: -0.025em;
            text-transform: uppercase;
            margin: 0 0 4px 0;
        }

        .company-address {
            font-size: 10px;
            color: #4b6b5d;
            line-height: 1.4;
            max-width: 320px;
            display: block;
        }

        .report-title {
            font-size: 18px;
            font-weight: 800;
            color: #059669;
            letter-spacing: -0.025em;
            text-transform: uppercase;
            margin: 0 0 8px 0;
        }

        .report-meta {
            font-size: 10px;
            color: #064e3b;
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .meta-item {
            display: block;
        }

        .meta-label {
            color: #000000;
            font-weight: 500;
        }

        /* Data Table */
        .report-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }

        .report-table th {
            border-top: 1px solid #a7f3d0;
            border-bottom: 2px solid #059669;
            border-right: 1px solid #a7f3d0;
            padding: 5px 8px;
            font-weight: 700;
            color: #064e3b;
            text-align: left;
            background-color: #d1fae5;
            font-size: 8.5px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .report-table th:first-child {
            border-left: 1px solid #a7f3d0;
        }

        .report-table td {
            border-bottom: 1px solid #a7f3d0;
            border-right: 1px solid #a7f3d0;
            padding: 5px 8px;
            vertical-align: middle;
            color: #061c11;
            font-size: 9.5px;
        }
        .report-table td:first-child {
            border-left: 1px solid #a7f3d0;
        }

        /* Zebra Striping */
        .report-table-striped tbody tr:nth-child(even):not(.total-row) {
            background-color: #f4faf6;
        }

        /* Totals Row */
        .report-table tr.total-row td {
            border-top: 2px solid #059669;
            border-bottom: 2px solid #059669;
            border-right: 1px solid #a7f3d0;
            font-weight: 700;
            background-color: #d1fae5;
            color: #064e3b;
            padding: 6px 8px;
            font-size: 10px;
        }
        .report-table tr.total-row td:first-child {
            border-left: 1px solid #a7f3d0;
        }

        /* Alignments & Formatting */
        .text-right {
            text-align: right !important;
        }

        .text-center {
            text-align: center !important;
        }

        .text-red {
            color: #ef4444 !important;
        }

        .nowrap {
            white-space: nowrap !important;
        }

        .tabular-nums {
            font-variant-numeric: tabular-nums;
            white-space: nowrap !important;
        }

        tbody.avoid-break {
            page-break-inside: avoid;
        }

        /* Sub-table styling for nested views */
        .item-subtable-container {
            padding: 5px 8px 6px 12px;
            background-color: #f4faf6;
            border-left: 2px solid #10b981;
            margin: 2px 4px 4px 4px;
            border-radius: 0 3px 3px 0;
            box-shadow: inset 0 1px 2px rgba(0,0,0,0.01);
        }

        .item-subtable-title {
            margin-bottom: 5px;
            font-weight: 700;
            color: #064e3b;
            font-size: 8.5px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .item-subtable {
            width: 100%;
            border-collapse: collapse;
        }

        .item-subtable th {
            border-bottom: 1px solid #a7f3d0 !important;
            border-top: none !important;
            border-right: 1px solid #a7f3d0 !important;
            background-color: transparent !important;
            color: #4b6b5d;
            font-weight: 700 !important;
            font-size: 7.5px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 2px 4px !important;
        }
        .item-subtable th:first-child {
            border-left: 1px solid #a7f3d0 !important;
        }

        .item-subtable td {
            border-bottom: 1px solid #a7f3d0 !important;
            border-right: 1px solid #a7f3d0 !important;
            font-size: 8.0px;
            padding: 2px 4px !important;
            color: #064e3b;
        }
        .item-subtable td:first-child {
            border-left: 1px solid #a7f3d0 !important;
        }

        .item-subtable tr:last-child td {
            border-bottom: none !important;
        }

        .purchase-parent-row {
            background-color: #f0fdf4;
            font-weight: normal;
        }

        /* Hide in printing */
        @media print {
            .no-print {
                display: none !important;
            }
            body {
                background-color: #ffffff;
            }
            @page {
                margin: 15mm 10mm 15mm 10mm;
            }
        }
    </style>
</head>
<body>
    <div style="padding: 15px;">
        @yield('content')
    </div>
</body>
</html>
