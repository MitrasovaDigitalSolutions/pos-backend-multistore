# Financial Print Reports Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Create printable, format-aware (A4/Letter/F4, Portrait/Landscape) HTML layouts for Laba Rugi (Profit & Loss), Pengeluaran (Expenses), and Pembelian (Purchases) reports.

**Architecture:** Implement three controller print actions in `ReportController.php` returning Blade views. The views will dynamically inject print-layout page CSS variables based on the requested format.

**Tech Stack:** Laravel, Blade, Vanilla CSS (`@media print`, `@page`), Eloquent, SQLite (for testing) / PostgreSQL (production).

---

### Task 1: Setup Routes & Controller Actions Placeholder

**Files:**
- Modify: `routes/api.php`
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`
- Test: `tests/Feature/PrintReportTest.php`

- [ ] **Step 1: Write print permission checks feature test**
  Write failing tests in `tests/Feature/PrintReportTest.php` checking that unauthorized users (e.g. cashiers) receive 403 Forbidden, and authorized users (admin/manager/supervisor) receive 200/OK.
  
  ```php
  <?php
  
  namespace Tests\Feature;
  
  use App\Models\User;
  use Database\Seeders\RolePermissionSeeder;
  use Illuminate\Foundation\Testing\RefreshDatabase;
  use Illuminate\Support\Facades\Hash;
  use Tests\TestCase;
  
  class PrintReportTest extends TestCase
  {
      use RefreshDatabase;
  
      protected User $adminUser;
      protected User $cashierUser;
  
      protected function setUp(): void
      {
          parent::setUp();
          $this->seed(RolePermissionSeeder::class);
  
          $this->adminUser = User::create([
              'name' => 'Admin User',
              'username' => 'admin_print',
              'password' => Hash::make('password'),
              'status' => 'active',
          ]);
          $this->adminUser->assignRole('admin');
  
          $this->cashierUser = User::create([
              'name' => 'Cashier User',
              'username' => 'cashier_print',
              'password' => Hash::make('password'),
              'status' => 'active',
          ]);
          $this->cashierUser->assignRole('cashier');
      }
  
      public function test_cashier_cannot_access_print_reports(): void
      {
          $this->actingAs($this->cashierUser, 'sanctum')
              ->getJson('/api/v1/reports/print/laba-rugi')
              ->assertStatus(403);
      }
  
      public function test_authorized_user_can_access_print_reports(): void
      {
          $response = $this->actingAs($this->adminUser, 'sanctum')
              ->getJson('/api/v1/reports/print/laba-rugi');
              
          // Initially will be 404 because view won't exist, but won't be 403
          $this->assertNotEquals(403, $response->status());
      }
  }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php`
  Expected: FAIL (routes not found or 404).

- [ ] **Step 3: Define routes and controller placeholders**
  Modify `routes/api.php` under the `view_reports` permission prefix group:
  
  ```php
          // Reports (view_reports)
          Route::middleware(['permission:view_reports'])->prefix('reports')->group(function () {
              Route::get('summary', [ReportController::class, 'summary']);
              Route::get('balance-sheet', [ReportController::class, 'balanceSheet']);
              Route::get('sales/daily', [ReportController::class, 'daily']);
              Route::get('chart-histories', [ReportController::class, 'chartHistories']);
              
              // Print layouts
              Route::get('print/laba-rugi', [ReportController::class, 'printLabaRugi']);
              Route::get('print/pengeluaran', [ReportController::class, 'printPengeluaran']);
              Route::get('print/pembelian', [ReportController::class, 'printPembelian']);
          });
  ```
  
  Define the placeholder actions in `app/Http/Controllers/Api/V1/ReportController.php`:
  
  ```php
      public function printLabaRugi(\Illuminate\Http\Request $request)
      {
          return response()->json(['message' => 'Laba Rugi Print placeholder']);
      }
  
      public function printPengeluaran(\Illuminate\Http\Request $request)
      {
          return response()->json(['message' => 'Pengeluaran Print placeholder']);
      }
  
      public function printPembelian(\Illuminate\Http\Request $request)
      {
          return response()->json(['message' => 'Pembelian Print placeholder']);
      }
  ```

- [ ] **Step 4: Run test to verify passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php`
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add routes/api.php app/Http/Controllers/Api/V1/ReportController.php tests/Feature/PrintReportTest.php
  git commit -m "feat: add report print routes and controller actions placeholders"
  ```

---

### Task 2: Base Layout Layout & Parameters Processing Helper

**Files:**
- Create: `resources/views/layouts/print-report.blade.php`
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`

- [ ] **Step 1: Write helper logic test**
  Add a test to verify layout params processing (A4, Letter, F4 paper size conversion) inside `tests/Feature/PrintReportTest.php`:
  
  ```php
      public function test_report_layout_resolution(): void
      {
          $response = $this->actingAs($this->adminUser, 'sanctum')
              ->getJson('/api/v1/reports/print/laba-rugi?paper_size=F4&orientation=landscape');
          
          $response->assertOk();
          $response->assertSee('8.5in 13in landscape'); // F4 size mapping
      }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_report_layout_resolution`
  Expected: FAIL (returns json placeholder instead of Blade view).

- [ ] **Step 3: Create base layout view**
  Create `resources/views/layouts/print-report.blade.php`:
  
  ```html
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
          }
  
          .btn-primary:hover {
              background-color: #2563eb;
          }
  
          .btn-secondary {
              background-color: #4b5563;
              color: #ffffff;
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
  ```

- [ ] **Step 4: Add parameter mapping to ReportController**
  Update `printLabaRugi` method in `app/Http/Controllers/Api/V1/ReportController.php` to resolve layout parameters:
  
  ```php
      public function printLabaRugi(\Illuminate\Http\Request $request)
      {
          $paperSize = $request->input('paper_size', 'A4');
          $orientation = $request->input('orientation', 'portrait');
  
          $sizes = [
              'A4' => 'A4',
              'Letter' => 'letter',
              'F4' => '8.5in 13in',
          ];
  
          $resolvedSize = $sizes[$paperSize] ?? 'A4';
          $pageSize = "{$resolvedSize} {$orientation}";
  
          return view('laba-rugi-print', [
              'pageSize' => $pageSize,
              'from' => $request->date('from') ?? now()->subDays(29)->startOfDay(),
              'to' => $request->date('to') ?? now()->endOfDay(),
              'reportData' => collect([]),
              'totalHJual' => 0,
              'totalHpp' => 0,
              'totalDiskon' => 0,
              'totalLabaRugi' => 0,
          ]);
      }
  ```
  Create an empty view file at `resources/views/laba-rugi-print.blade.php`:
  ```html
  @extends('layouts.print-report')
  @section('title', 'Laporan Laba Rugi')
  @section('content')
  <!-- Placeholder to satisfy size check -->
  <div style="display:none">{{ $pageSize }}</div>
  @endsection
  ```

- [ ] **Step 5: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_report_layout_resolution`
  Expected: PASS.

- [ ] **Step 6: Commit**
  ```bash
  git add resources/views/layouts/print-report.blade.php resources/views/laba-rugi-print.blade.php app/Http/Controllers/Api/V1/ReportController.php
  git commit -m "feat: add base printing layout view and page size calculation"
  ```

---

### Task 3: Laba Rugi Print Action Implementation

**Files:**
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`
- Modify: `resources/views/laba-rugi-print.blade.php`
- Modify: `tests/Feature/PrintReportTest.php`

- [ ] **Step 1: Add a test for Laba Rugi printing**
  Write tests in `tests/Feature/PrintReportTest.php` validating daily sales/expenses aggregation:
  
  ```php
      public function test_laba_rugi_print_data(): void
      {
          // Seed necessary accounts
          $account = \App\Models\CashAccount::create(['id' => 1, 'nama' => 'Kas Kasir', 'tipe' => 'register', 'saldo' => 5000000]);
          $category = \App\Models\ExpenseCategory::create(['nama' => 'Wifi', 'is_recurring' => true]);
  
          // Create product
          $product = \App\Models\Product::create([
              'nama' => 'Buku',
              'barcode' => '112233',
              'stok' => 20,
              'harga_beli' => 6000,
              'harga_jual' => 10000,
              'status' => 'active',
          ]);
  
          // Create sale today
          $sale = \App\Models\Sale::create([
              'nomor_transaksi' => 'TRX-99',
              'subtotal' => 10000,
              'total' => 10000,
              'metode_pembayaran' => 'cash',
              'status' => 'completed',
              'user_id' => $this->adminUser->id,
              'created_at' => now(),
          ]);
          $sale->items()->create([
              'product_id' => $product->id,
              'nama_produk' => 'Buku',
              'kuantitas' => 1,
              'harga_beli' => 6000,
              'harga_jual' => 10000,
              'harga_satuan' => 10000,
              'subtotal' => 10000,
          ]);
  
          // Create expense today
          \App\Models\Expense::create([
              'expense_category_id' => $category->id,
              'cash_account_id' => $account->id,
              'amount' => 3000,
              'tanggal' => now()->toDateString(),
              'user_id' => $this->adminUser->id,
          ]);
  
          $response = $this->actingAs($this->adminUser, 'sanctum')
              ->getJson('/api/v1/reports/print/laba-rugi');
  
          $response->assertOk();
          $response->assertSee('PENJUALAN BARANG');
          $response->assertSee('PENGELUARAN / BIAYA');
          $response->assertSee('Rp 10.000'); // Sales HJual
          $response->assertSee('-Rp 3.000'); // Expense amount
      }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_laba_rugi_print_data`
  Expected: FAIL.

- [ ] **Step 3: Implement data aggregation in ReportController**
  Update `printLabaRugi` in `app/Http/Controllers/Api/V1/ReportController.php`:
  
  ```php
      public function printLabaRugi(\Illuminate\Http\Request $request)
      {
          $paperSize = $request->input('paper_size', 'A4');
          $orientation = $request->input('orientation', 'portrait');
  
          $sizes = [
              'A4' => 'A4',
              'Letter' => 'letter',
              'F4' => '8.5in 13in',
          ];
          $resolvedSize = $sizes[$paperSize] ?? 'A4';
          $pageSize = "{$resolvedSize} {$orientation}";
  
          $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
          $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();
  
          $driver = DB::connection()->getDriverName();
          $dateExpression = $driver === 'sqlite' ? "date(created_at)" : "DATE(created_at)";
  
          // 1. Grouped Daily Sales
          $sales = Sale::with(['items'])
              ->where('status', 'completed')
              ->whereBetween('created_at', [$from, $to])
              ->select(DB::raw("{$dateExpression} as date"))
              ->selectRaw('SUM(subtotal) as subtotal')
              ->selectRaw('SUM(diskon) as diskon')
              ->groupBy('date')
              ->get()
              ->map(function ($s) {
                  // Fetch COGS of transactions completed on this date
                  $cogs = DB::table('sale_items')
                      ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                      ->where('sales.status', 'completed')
                      ->whereDate('sales.created_at', $s->date)
                      ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as total_cogs')
                      ->value('total_cogs') ?: 0;
  
                  return [
                      'tanggal' => \Carbon\Carbon::parse($s->date)->format('d/m/Y'),
                      'date_raw' => $s->date,
                      'no_faktur' => 'R43-' . \Carbon\Carbon::parse($s->date)->format('dmy') . '001',
                      'keterangan' => 'PENJUALAN BARANG',
                      'tipe' => 'sale',
                      'h_jual' => (int) $s->subtotal,
                      'hpp' => (int) $cogs,
                      'diskon' => (int) $s->diskon,
                      'laba_rugi' => (int) $s->subtotal - (int) $s->diskon - (int) $cogs,
                  ];
              });
  
          // 2. Grouped Daily Expenses
          $expenses = Expense::whereDate('tanggal', '>=', $from->toDateString())
              ->whereDate('tanggal', '<=', $to->toDateString())
              ->select(DB::raw('tanggal as date'))
              ->selectRaw('SUM(amount) as total_amount')
              ->groupBy('date')
              ->get()
              ->map(function ($e) {
                  $dateStr = \Carbon\Carbon::parse($e->date)->toDateString();
                  return [
                      'tanggal' => \Carbon\Carbon::parse($e->date)->format('d/m/Y'),
                      'date_raw' => $dateStr,
                      'no_faktur' => 'R31-' . \Carbon\Carbon::parse($e->date)->format('dmy') . '013',
                      'keterangan' => 'PENGELUARAN / BIAYA',
                      'tipe' => 'expense',
                      'h_jual' => 0,
                      'hpp' => -(int) $e->total_amount,
                      'diskon' => 0,
                      'laba_rugi' => -(int) $e->total_amount,
                  ];
              });
  
          // 3. Merge & Sort Chronologically
          $reportData = $sales->concat($expenses)
              ->sortBy(function ($item) {
                  // If on the same day, list sales first, then expenses
                  return $item['date_raw'] . ($item['tipe'] === 'sale' ? '0' : '1');
              })
              ->values();
  
          $totalHJual = $sales->sum('h_jual');
          $totalHpp = $sales->sum('hpp') + $expenses->sum('hpp');
          $totalDiskon = $sales->sum('diskon');
          $totalLabaRugi = $reportData->sum('laba_rugi');
  
          return view('laba-rugi-print', [
              'pageSize' => $pageSize,
              'from' => $from,
              'to' => $to,
              'reportData' => $reportData,
              'totalHJual' => $totalHJual,
              'totalHpp' => $totalHpp,
              'totalDiskon' => $totalDiskon,
              'totalLabaRugi' => $totalLabaRugi,
          ]);
      }
  ```

- [ ] **Step 4: Implement Laba Rugi template layout**
  Update `resources/views/laba-rugi-print.blade.php`:
  
  ```html
  @extends('layouts.print-report')
  @section('title', 'Laporan Laba Rugi')
  @section('content')
  @php
      $formatCurrency = static fn ($amount) => ($amount < 0 ? '-' : '') . 'Rp ' . number_format(abs((int) $amount), 0, ',', '.');
      $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
      $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
      $storePhone = config('app.store_phone', env('STORE_PHONE'));
  @php
  
  <div class="report-header">
      <div class="company-name">{{ $storeName }}</div>
      @if($storeAddress)
          <div class="company-address">{{ $storeAddress }}</div>
      @endif
      
      <div class="report-title">LAPORAN LABA RUGI</div>
      
      <div class="report-meta">
          <div>BULAN / PERIODE: {{ $from->format('d/m/Y') }} S/D {{ $to->format('d/m/Y') }}</div>
          <div>TANGGAL CETAK: {{ now()->format('d/m/Y H:i') }}</div>
      </div>
  </div>
  
  <table class="report-table">
      <thead>
          <tr>
              <th style="width: 5%">NO</th>
              <th style="width: 12%">TANGGAL</th>
              <th style="width: 15%">NO. FAKTUR</th>
              <th>KETERANGAN</th>
              <th style="width: 15%" class="text-right">H.JUAL</th>
              <th style="width: 15%" class="text-right">HPP</th>
              <th style="width: 10%" class="text-right">DISKON</th>
              <th style="width: 15%" class="text-right">LABA RUGI</th>
          </tr>
      </thead>
      <tbody>
          @forelse($reportData as $index => $row)
              <tr>
                  <td class="text-center">{{ $index + 1 }}</td>
                  <td>{{ $row['tanggal'] }}</td>
                  <td>{{ $row['no_faktur'] }}</td>
                  <td>{{ $row['keterangan'] }}</td>
                  <td class="text-right">{{ $row['h_jual'] > 0 ? $formatCurrency($row['h_jual']) : '' }}</td>
                  <td class="text-right {{ $row['hpp'] < 0 ? 'text-red' : '' }}">
                      {{ $row['hpp'] != 0 ? $formatCurrency($row['hpp']) : '' }}
                  </td>
                  <td class="text-right">{{ $row['diskon'] > 0 ? $formatCurrency($row['diskon']) : '' }}</td>
                  <td class="text-right {{ $row['laba_rugi'] < 0 ? 'text-red' : '' }}">
                      {{ $formatCurrency($row['laba_rugi']) }}
                  </td>
              </tr>
          @empty
              <tr>
                  <td colspan="8" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
              </tr>
          @endforelse
          
          <tr class="total-row">
              <td colspan="4" class="text-right">TOTAL</td>
              <td class="text-right">{{ $formatCurrency($totalHJual) }}</td>
              <td class="text-right {{ $totalHpp < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalHpp) }}</td>
              <td class="text-right">{{ $formatCurrency($totalDiskon) }}</td>
              <td class="text-right {{ $totalLabaRugi < 0 ? 'text-red' : '' }}">{{ $formatCurrency($totalLabaRugi) }}</td>
          </tr>
      </tbody>
  </table>
  @endsection
  ```

- [ ] **Step 5: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_laba_rugi_print_data`
  Expected: PASS.

- [ ] **Step 6: Commit**
  ```bash
  git add app/Http/Controllers/Api/V1/ReportController.php resources/views/laba-rugi-print.blade.php
  git commit -m "feat: implement daily laba rugi print controller logic and layout"
  ```

---

### Task 4: Pengeluaran Print Action Implementation

**Files:**
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`
- Create: `resources/views/pengeluaran-print.blade.php`
- Modify: `tests/Feature/PrintReportTest.php`

- [ ] **Step 1: Write test for Pengeluaran printing**
  Write tests in `tests/Feature/PrintReportTest.php` validating expenses log details:
  
  ```php
      public function test_pengeluaran_print_data(): void
      {
          $account = \App\Models\CashAccount::create(['id' => 2, 'nama' => 'Kas Utama', 'tipe' => 'main', 'saldo' => 5000000]);
          $category = \App\Models\ExpenseCategory::create(['nama' => 'Listrik', 'is_recurring' => true]);
  
          \App\Models\Expense::create([
              'expense_category_id' => $category->id,
              'cash_account_id' => $account->id,
              'amount' => 150000,
              'tanggal' => '2026-06-19',
              'catatan' => 'Tagihan PLN Juni',
              'user_id' => $this->adminUser->id,
          ]);
  
          $response = $this->actingAs($this->adminUser, 'sanctum')
              ->getJson('/api/v1/reports/print/pengeluaran');
  
          $response->assertOk();
          $response->assertSee('LAPORAN OPERASIONAL PENGELUARAN');
          $response->assertSee('Listrik');
          $response->assertSee('Tagihan PLN Juni');
          $response->assertSee('Kas Utama');
          $response->assertSee('Rp 150.000');
      }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_pengeluaran_print_data`
  Expected: FAIL.

- [ ] **Step 3: Implement printPengeluaran method**
  Update `printPengeluaran` in `app/Http/Controllers/Api/V1/ReportController.php`:
  
  ```php
      public function printPengeluaran(\Illuminate\Http\Request $request)
      {
          $paperSize = $request->input('paper_size', 'A4');
          $orientation = $request->input('orientation', 'portrait');
  
          $sizes = [
              'A4' => 'A4',
              'Letter' => 'letter',
              'F4' => '8.5in 13in',
          ];
          $resolvedSize = $sizes[$paperSize] ?? 'A4';
          $pageSize = "{$resolvedSize} {$orientation}";
  
          $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
          $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();
  
          $expenses = Expense::with(['category', 'cashAccount', 'user'])
              ->whereDate('tanggal', '>=', $from->toDateString())
              ->whereDate('tanggal', '<=', $to->toDateString())
              ->orderBy('tanggal')
              ->orderBy('id')
              ->get();
  
          $totalAmount = $expenses->sum('amount');
  
          return view('pengeluaran-print', [
              'pageSize' => $pageSize,
              'from' => $from,
              'to' => $to,
              'expenses' => $expenses,
              'totalAmount' => $totalAmount,
          ]);
      }
  ```

- [ ] **Step 4: Create Pengeluaran print template**
  Create `resources/views/pengeluaran-print.blade.php`:
  
  ```html
  @extends('layouts.print-report')
  @section('title', 'Laporan Pengeluaran')
  @section('content')
  @php
      $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
      $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
      $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
      $storePhone = config('app.store_phone', env('STORE_PHONE'));
  @php
  
  <div class="report-header">
      <div class="company-name">{{ $storeName }}</div>
      @if($storeAddress)
          <div class="company-address">{{ $storeAddress }}</div>
      @endif
      
      <div class="report-title">LAPORAN OPERASIONAL PENGELUARAN</div>
      
      <div class="report-meta">
          <div>BULAN / PERIODE: {{ $from->format('d/m/Y') }} S/D {{ $to->format('d/m/Y') }}</div>
          <div>TANGGAL CETAK: {{ now()->format('d/m/Y H:i') }}</div>
      </div>
  </div>
  
  <table class="report-table">
      <thead>
          <tr>
              <th style="width: 5%">NO</th>
              <th style="width: 12%">TANGGAL</th>
              <th style="width: 18%">NO. PENGELUARAN</th>
              <th style="width: 20%">NAMA OPERASIONAL</th>
              <th>CATATAN</th>
              <th style="width: 15%">SUMBER KAS</th>
              <th style="width: 15%" class="text-right">JUMLAH</th>
          </tr>
      </thead>
      <tbody>
          @forelse($expenses as $index => $row)
              <tr>
                  <td class="text-center">{{ $index + 1 }}</td>
                  <td>{{ $row->tanggal->format('d/m/Y') }}</td>
                  <td>{{ $row->nomor_pengeluaran }}</td>
                  <td>{{ $row->category->nama ?? 'Umum' }}</td>
                  <td>{{ $row->catatan ?? '-' }}</td>
                  <td>{{ $row->cashAccount->nama ?? '-' }}</td>
                  <td class="text-right">{{ $formatCurrency($row->amount) }}</td>
              </tr>
          @empty
              <tr>
                  <td colspan="7" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
              </tr>
          @endforelse
          
          <tr class="total-row">
              <td colspan="6" class="text-right">TOTAL</td>
              <td class="text-right">{{ $formatCurrency($totalAmount) }}</td>
          </tr>
      </tbody>
  </table>
  @endsection
  ```

- [ ] **Step 5: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_pengeluaran_print_data`
  Expected: PASS.

- [ ] **Step 6: Commit**
  ```bash
  git add app/Http/Controllers/Api/V1/ReportController.php resources/views/pengeluaran-print.blade.php
  git commit -m "feat: implement print operation expenses report layout and logic"
  ```

---

### Task 5: Pembelian Print Action Implementation

**Files:**
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`
- Create: `resources/views/pembelian-print.blade.php`
- Modify: `tests/Feature/PrintReportTest.php`

- [ ] **Step 1: Write test for Pembelian printing**
  Write tests in `tests/Feature/PrintReportTest.php` validating Purchase invoice and sub-table item detail list:
  
  ```php
      public function test_pembelian_print_data(): void
      {
          // Setup supplier
          $supplier = \App\Models\Supplier::create(['nama' => 'PT USAHA BARU BAN', 'telepon' => '0271', 'alamat' => 'Solo']);
          
          // Setup product
          $product = \App\Models\Product::create([
              'nama' => 'BAN LUAR GT 1558012',
              'barcode' => 'GT155',
              'stok' => 10,
              'harga_beli' => 380060,
              'harga_jual' => 450000,
              'status' => 'active',
          ]);
  
          // Create stock receiving
          $receiving = \App\Models\StockReceiving::create([
              'nomor_penerimaan' => 'RCV-01',
              'supplier_id' => $supplier->id,
              'supplier' => $supplier->nama,
              'nomor_faktur' => 'R21-180626001',
              'tanggal_terima' => '2026-06-18',
              'nilai_faktur' => 1520240,
              'status' => 'completed',
              'status_pembayaran' => 'paid',
              'user_id' => $this->adminUser->id,
          ]);
          
          $receiving->items()->create([
              'product_id' => $product->id,
              'kuantitas' => 4,
              'harga_beli' => 380060,
          ]);
  
          $response = $this->actingAs($this->adminUser, 'sanctum')
              ->getJson('/api/v1/reports/print/pembelian');
  
          $response->assertOk();
          $response->assertSee('LAPORAN PEMBELIAN');
          $response->assertSee('PT USAHA BARU BAN');
          $response->assertSee('R21-180626001');
          $response->assertSee('BAN LUAR GT 1558012');
          $response->assertSee('Rp 1.520.240'); // total faktur
          $response->assertSee('Rp 380.060'); // item harga_beli
      }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_pembelian_print_data`
  Expected: FAIL.

- [ ] **Step 3: Implement printPembelian method**
  Update `printPembelian` in `app/Http/Controllers/Api/V1/ReportController.php`:
  
  ```php
      public function printPembelian(\Illuminate\Http\Request $request)
      {
          $paperSize = $request->input('paper_size', 'A4');
          $orientation = $request->input('orientation', 'portrait');
  
          $sizes = [
              'A4' => 'A4',
              'Letter' => 'letter',
              'F4' => '8.5in 13in',
          ];
          $resolvedSize = $sizes[$paperSize] ?? 'A4';
          $pageSize = "{$resolvedSize} {$orientation}";
  
          $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
          $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();
  
          $receivings = StockReceiving::with(['items.product', 'user', 'supplier_relationship'])
              ->where('status', 'completed')
              ->whereDate('tanggal_terima', '>=', $from->toDateString())
              ->whereDate('tanggal_terima', '<=', $to->toDateString())
              ->orderBy('tanggal_terima')
              ->orderBy('id')
              ->get();
  
          $totalAmount = $receivings->sum('nilai_faktur');
  
          return view('pembelian-print', [
              'pageSize' => $pageSize,
              'from' => $from,
              'to' => $to,
              'receivings' => $receivings,
              'totalAmount' => $totalAmount,
          ]);
      }
  ```

- [ ] **Step 4: Create Pembelian print template**
  Create `resources/views/pembelian-print.blade.php` (including nested item lists matching Image 2 style):
  
  ```html
  @extends('layouts.print-report')
  @section('title', 'Laporan Pembelian')
  @section('content')
  @php
      $formatCurrency = static fn ($amount) => 'Rp ' . number_format((int) $amount, 0, ',', '.');
      $storeName = config('app.store_name', env('STORE_NAME', 'Mitra Buana Motor'));
      $storeAddress = config('app.store_address', env('STORE_ADDRESS'));
      $storePhone = config('app.store_phone', env('STORE_PHONE'));
  @php
  
  <style>
      .item-subtable {
          width: 95%;
          margin: 4px 0 8px auto;
          border-collapse: collapse;
      }
      .item-subtable th {
          border-top: 1px dotted #9ca3af !important;
          border-bottom: 1px dotted #9ca3af !important;
          background-color: transparent !important;
          font-weight: normal !important;
          font-size: 10px;
          padding: 3px 4px !important;
      }
      .item-subtable td {
          border-bottom: none !important;
          font-size: 10px;
          padding: 3px 4px !important;
          color: #374151;
      }
  </style>
  
  <div class="report-header">
      <div class="company-name">{{ $storeName }}</div>
      @if($storeAddress)
          <div class="company-address">{{ $storeAddress }}</div>
      @endif
      
      <div class="report-title">LAPORAN PEMBELIAN</div>
      
      <div class="report-meta">
          <div>BULAN / PERIODE: {{ $from->format('d/m/Y') }} S/D {{ $to->format('d/m/Y') }}</div>
          <div>TANGGAL CETAK: {{ now()->format('d/m/Y H:i') }}</div>
      </div>
  </div>
  
  <table class="report-table">
      <thead>
          <tr>
              <th style="width: 5%">NO</th>
              <th style="width: 12%">TANGGAL</th>
              <th style="width: 18%">NO. FAKTUR</th>
              <th>SUPPLIER</th>
              <th style="width: 12%">OPERATOR</th>
              <th style="width: 12%">PEMB</th>
              <th style="width: 8%" class="text-right">DISC (%)</th>
              <th style="width: 8%" class="text-right">PPN (%)</th>
              <th style="width: 15%" class="text-right">JUMLAH</th>
          </tr>
      </thead>
      <tbody>
          @forelse($receivings as $index => $row)
              <!-- Parent Row -->
              <tr style="background-color: #f9fafb; font-weight: bold;">
                  <td class="text-center">{{ $index + 1 }}</td>
                  <td>{{ $row->tanggal_terima->format('d/m/Y') }}</td>
                  <td>{{ $row->nomor_faktur ?? $row->nomor_penerimaan }}</td>
                  <td>{{ $row->supplier ?: ($row->supplier_relationship->nama ?? '-') }}</td>
                  <td>{{ $row->user->name ?? '-' }}</td>
                  <td>{{ $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO' }}</td>
                  <td class="text-right">0</td>
                  <td class="text-right">0</td>
                  <td class="text-right">{{ $formatCurrency($row->nilai_faktur) }}</td>
              </tr>
              
              <!-- Nested Item List -->
              <tr>
                  <td></td>
                  <td colspan="8" style="padding: 0;">
                      <table class="item-subtable">
                          <thead>
                              <tr>
                                  <th>NAMA BARANG</th>
                                  <th style="width: 15%">SATUAN</th>
                                  <th style="width: 15%" class="text-right">QTY</th>
                                  <th style="width: 20%" class="text-right">HARGA BELI</th>
                                  <th style="width: 20%" class="text-right">SUBTOTAL</th>
                              </tr>
                          </thead>
                          <tbody>
                              @foreach($row->items as $item)
                                  <tr>
                                      <td>*** {{ $item->product->nama ?? 'Produk Dihapus' }}</td>
                                      <td>PCS</td>
                                      <td class="text-right">{{ $item->kuantitas }}</td>
                                      <td class="text-right">{{ $formatCurrency($item->harga_beli) }}</td>
                                      <td class="text-right">{{ $formatCurrency($item->kuantitas * $item->harga_beli) }}</td>
                                  </tr>
                              @endforeach
                          </tbody>
                      </table>
                  </td>
              </tr>
          @empty
              <tr>
                  <td colspan="9" class="text-center" style="padding: 20px 0;">Tidak ada data pada periode ini.</td>
              </tr>
          @endforelse
          
          <tr class="total-row">
              <td colspan="8" class="text-right">TOTAL</td>
              <td class="text-right">{{ $formatCurrency($totalAmount) }}</td>
          </tr>
      </tbody>
  </table>
  @endsection
  ```

- [ ] **Step 5: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_pembelian_print_data`
  Expected: PASS.

- [ ] **Step 6: Commit**
  ```bash
  git add app/Http/Controllers/Api/V1/ReportController.php resources/views/pembelian-print.blade.php
  git commit -m "feat: implement print purchases report layout with item sub-tables"
  ```

---

### Task 6: OpenAPI documentation and final run of tests

**Files:**
- Modify: `public/openapi.json`

- [ ] **Step 1: Write openapi spec verify test**
  Ensure the openapi file contains definitions of print endpoints:
  
  ```php
      public function test_openapi_has_print_definitions(): void
      {
          $content = file_get_contents(public_path('openapi.json'));
          $this->assertStringContainsString('/api/v1/reports/print/laba-rugi', $content);
          $this->assertStringContainsString('/api/v1/reports/print/pengeluaran', $content);
          $this->assertStringContainsString('/api/v1/reports/print/pembelian', $content);
      }
  ```

- [ ] **Step 2: Run test to verify it fails**
  Run: `php artisan test tests/Feature/PrintReportTest.php --filter=test_openapi_has_print_definitions`
  Expected: FAIL.

- [ ] **Step 3: Update public/openapi.json**
  Implement a temporary PHP script or edit `public/openapi.json` to insert print endpoints:
  
  Add paths:
  `/api/v1/reports/print/laba-rugi`, `/api/v1/reports/print/pengeluaran`, and `/api/v1/reports/print/pembelian`.
  
  Let's create a scratch PHP script `C:\Users\Hanung Addi\.gemini\antigravity\brain\0233e701-bc27-463f-84ba-2a44bd4a4ab0\scratch\update_openapi_print.php`:
  
  ```php
  <?php
  $filePath = 'g:/work/Random/pos-app/backend/public/openapi.json';
  $json = json_decode(file_get_contents($filePath), true);
  
  $commonParams = [
      [
          "name" => "from",
          "in" => "query",
          "required" => false,
          "schema" => ["type" => "string", "format" => "date"],
          "description" => "Start date (YYYY-MM-DD)"
      ],
      [
          "name" => "to",
          "in" => "query",
          "required" => false,
          "schema" => ["type" => "string", "format" => "date"],
          "description" => "End date (YYYY-MM-DD)"
      ],
      [
          "name" => "paper_size",
          "in" => "query",
          "required" => false,
          "schema" => ["type" => "string", "enum" => ["A4", "Letter", "F4"]],
          "description" => "Paper size format"
      ],
      [
          "name" => "orientation",
          "in" => "query",
          "required" => false,
          "schema" => ["type" => "string", "enum" => ["portrait", "landscape"]],
          "description" => "Layout orientation"
      ]
  ];
  
  $json['paths']['/api/v1/reports/print/laba-rugi'] = [
      "get" => [
          "tags" => ["Reports"],
          "summary" => "Print Laba Rugi Report",
          "description" => "Returns a print-ready HTML layout summarizing daily sales and expenses.",
          "security" => [["BearerAuth" => []]],
          "parameters" => $commonParams,
          "responses" => [
              "200" => [
                  "description" => "HTML page returned.",
                  "content" => ["text/html" => ["schema" => ["type" => "string"]]]
              ]
          ]
      ]
  ];
  
  $json['paths']['/api/v1/reports/print/pengeluaran'] = [
      "get" => [
          "tags" => ["Reports"],
          "summary" => "Print Pengeluaran Report",
          "description" => "Returns a print-ready HTML layout listing all operational expenses.",
          "security" => [["BearerAuth" => []]],
          "parameters" => $commonParams,
          "responses" => [
              "200" => [
                  "description" => "HTML page returned.",
                  "content" => ["text/html" => ["schema" => ["type" => "string"]]]
              ]
          ]
      ]
  ];
  
  $json['paths']['/api/v1/reports/print/pembelian'] = [
      "get" => [
          "tags" => ["Reports"],
          "summary" => "Print Pembelian Report",
          "description" => "Returns a print-ready HTML layout listing purchase invoice details.",
          "security" => [["BearerAuth" => []]],
          "parameters" => $commonParams,
          "responses" => [
              "200" => [
                  "description" => "HTML page returned.",
                  "content" => ["text/html" => ["schema" => ["type" => "string"]]]
              ]
          ]
      ]
  ];
  
  file_put_contents($filePath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  ```
  Run the script to update the json.

- [ ] **Step 4: Run test to verify it passes**
  Run: `php artisan test tests/Feature/PrintReportTest.php`
  Expected: PASS.

- [ ] **Step 5: Commit**
  ```bash
  git add public/openapi.json
  git commit -m "docs: document print report endpoints in openapi.json"
  ```
