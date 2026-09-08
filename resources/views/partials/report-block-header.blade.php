<table class="report-header-table">
    <tr>
        <td class="company-info-cell">
            <h2 class="company-name">{{ $store_name }}</h2>
        </td>
        <td class="report-info-cell">
            <h1 class="report-title">{{ $title }}</h1>
            @if(!empty($subtitle))
                <div class="report-subtitle" style="font-size: 9px; color: #064e3b; margin-top: -6px; margin-bottom: 6px; font-style: italic;">{{ $subtitle }}</div>
            @endif
            <div class="report-meta">
                <div class="meta-item"><span class="meta-label">Per:</span> {{ $as_of_date }}</div>
                <div class="meta-item"><span class="meta-label">Tgl Cetak:</span> {{ now()->format('d/m/Y H:i') }}</div>
            </div>
        </td>
    </tr>
</table>
