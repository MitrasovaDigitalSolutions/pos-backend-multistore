<?php

namespace App\Exports;

use App\Services\StockOpnameSheetService;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class StockOpnameSheetExport extends DefaultValueBinder implements FromQuery, WithHeadings, WithMapping, WithColumnWidths, WithCustomValueBinder, WithStrictNullComparison
{
    protected ?string $categoryFilter;
    protected ?string $storeUid;
    protected int $rowNumber = 0;

    public function __construct(?string $categoryFilter = null, ?string $storeUid = null)
    {
        $this->categoryFilter = $categoryFilter;
        $this->storeUid = $storeUid;
    }

    public function query(): Builder
    {
        return StockOpnameSheetService::productsQuery($this->categoryFilter, $this->storeUid);
    }

    public function headings(): array
    {
        return [
            'NO',
            'KATEGORI',
            'BARCODE',
            'NAMA PRODUK',
            'SISTEM',
            'FISIK',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 8,
            'B' => 25,
            'C' => 20,
            'D' => 45,
            'E' => 12,
            'F' => 12,
        ];
    }

    /**
     * Kolom BARCODE (C) ditulis sebagai teks eksplisit agar tidak berubah jadi
     * notasi ilmiah / hilang leading zero, tanpa trik formula ="..." yang
     * tampil 0 di viewer yang tidak mengkalkulasi formula.
     */
    public function bindValue(Cell $cell, $value)
    {
        if ($cell->getColumn() === 'C' && $cell->getRow() > 1) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function map($product): array
    {
        $this->rowNumber++;

        return [
            $this->rowNumber,
            $product->category_nama ?: 'TANPA KATEGORI',
            $product->barcode ?: '-',
            $product->nama,
            (float) ($product->stok ?? 0),
            0,
        ];
    }
}

