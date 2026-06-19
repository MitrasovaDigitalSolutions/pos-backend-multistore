# Design Spec - Financial Print Reports (Laba Rugi, Pengeluaran, Pembelian)

This specification defines the printable HTML reports for Profit & Loss (Laba Rugi), Operational Expenses (Pengeluaran), and Purchase Invoices (Pembelian) on the backend.

---

## 1. Requirements & Scope
- **Format**: Printable HTML layout, styled for modern web browsers.
- **Controls**: Float/sticky toolbar containing "Cetak" (`window.print()`) and "Tutup" (`window.close()`) buttons.
- **Paper Formats**: Dynamic CSS injection supporting `A4`, `Letter`, and `F4` (Folio) paper sizes in both `portrait` and `landscape` orientations.
- **Date Filters**: Filter query parameters: `from` and `to` (inclusive, `YYYY-MM-DD` format).
- **Access Control**: Shielded behind the `view_reports` permission middleware.

---

## 2. API Routes
The following endpoints will be registered under the existing Sanctum auth and `view_reports` permission middleware:

```php
Route::middleware(['auth:sanctum', 'permission:view_reports'])->prefix('reports')->group(function () {
    Route::get('print/laba-rugi', [ReportController::class, 'printLabaRugi']);
    Route::get('print/pengeluaran', [ReportController::class, 'printPengeluaran']);
    Route::get('print/pembelian', [ReportController::class, 'printPembelian']);
});
```

---

## 3. Database Queries & Data Aggregation

### A. Laba Rugi (Profit & Loss)
This report combines POS checkout sales and operational expenses chronologically in a daily summary format.

1. **Daily Sales**:
   - Query completed `sales` where `created_at` is between `from` and `to`.
   - Group by date.
   - For each day, aggregate:
     - `h_jual` = sum of sale `subtotal`
     - `diskon` = sum of sale `diskon`
     - `hpp` = sum of `sale_items.harga_beli * sale_items.kuantitas`
     - `laba_rugi` = `h_jual - diskon - hpp`
2. **Daily Expenses**:
   - Query `expenses` where `tanggal` is between `from` and `to`.
   - Group by date (`tanggal`).
   - For each day, aggregate:
     - `amount` = sum of expense `amount`
3. **Combination & Chronological Sorting**:
   - Merge both collections.
   - Sort chronologically by date.
   - Render expenses with negative HPP and negative Laba Rugi value to match the layout formatting in reference image.

### B. Pengeluaran (Operational Expenses)
- Query `expenses` where `tanggal` is between `from` and `to`.
- Eager load `category` and `user`.
- Sorted chronologically by `tanggal` and `id`.

### C. Pembelian (Purchase Report)
- Query completed `stock_receivings` where `tanggal_terima` is between `from` and `to`.
- Eager load `items.product`, `user`, and `supplier_relationship`.
- Sorted chronologically by `tanggal_terima` and `id`.

---

## 4. UI/UX & Layout Formatting
- **Typography**: Clean, sans-serif font family (`Inter`, `system-ui`).
- **Colors**: High-contrast dark text on solid white background. Negative amounts (losses or expenses) highlighted in a readable red tone.
- **Formatting**:
  - Currency: Formatted as Indonesian Rupiah (e.g., `Rp 15.000.000` or `-Rp 35.000`).
  - Dates: Formatted as `DD/MM/YYYY`.
- **Dynamic `@page`**:
  - Automatically injected size: A4 (`A4`), Letter (`letter`), or F4 (`8.5in 13in`).
  - Automatically injected orientation: `portrait` or `landscape`.

---

## 5. Verification Plan
- **Feature Tests**:
  - `tests/Feature/PrintReportTest.php` verifying:
    - Permissions gate check (cashier blocked; admin/manager authorized).
    - Laba Rugi endpoint groups sales/expenses daily and computes net profit correctly.
    - Pengeluaran endpoint outputs operational logs.
    - Pembelian endpoint lists purchase invoices and eager-loaded item sub-tables.
    - Validate query filters (`from`, `to`) and layout parameter defaults.
