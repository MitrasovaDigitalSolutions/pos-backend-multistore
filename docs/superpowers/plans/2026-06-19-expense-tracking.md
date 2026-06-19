# Expense Tracking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Implement full expense tracking (operational expenses like electricity and wifi vs. asset purchases) integrated with the cash ledger, role permissions, activity logs, dashboard summary reports, and upcoming/overdue recurring alerts.

**Architecture:** We will create two new tables (`expense_categories` and `expenses`), update `cash_ledger` with a foreign key, and use Eloquent observers on the `Expense` model to automatically sync outflows (credits) to the ledger. We will add custom HTTP controllers for CRUD operations and report metrics.

**Tech Stack:** Laravel, Eloquent, Postgres, SQLite, PHPUnit.

---

### Task 1: Database Migrations

**Files:**
- Create: `database/migrations/2026_06_19_000001_create_expense_tables.php`

- [ ] **Step 1: Write migration code**
  Create the migration defining the schema:
  ```php
  <?php

  use Illuminate\Database\Migrations\Migration;
  use Illuminate\Database\Schema\Blueprint;
  use Illuminate\Support\Facades\Schema;

  return new class extends Migration
  {
      public function up(): void
      {
          Schema::create('expense_categories', function (Blueprint $table) {
              $table->id();
              $table->string('nama')->unique();
              $table->text('keterangan')->nullable();
              $table->boolean('is_recurring')->default(false);
              $table->integer('hari_jatuh_tempo')->nullable(); // 1-31
              $table->timestamps();
          });

          Schema::create('expenses', function (Blueprint $table) {
              $table->id();
              $table->string('nomor_pengeluaran')->unique();
              $table->string('nama');
              $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
              $table->foreignId('cash_account_id')->constrained('cash_accounts')->restrictOnDelete();
              $table->integer('amount'); // Positive integer representing cost
              $table->text('catatan')->nullable();
              $table->date('tanggal');
              $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
              $table->timestamps();
          });

          Schema::table('cash_ledger', function (Blueprint $table) {
              $table->foreignId('expense_id')->nullable()->constrained('expenses')->cascadeOnDelete();
          });
      }

      public function down(): void
      {
          Schema::table('cash_ledger', function (Blueprint $table) {
              $table->dropForeign(['expense_id']);
              $table->dropColumn('expense_id');
          });
          Schema::dropIfExists('expenses');
          Schema::dropIfExists('expense_categories');
      }
  };
  ```

- [ ] **Step 2: Run migration to verify it executes successfully**
  Run: `php artisan migrate`
  Expected: Successful migration output.

- [ ] **Step 3: Commit**
  ```bash
  git add database/migrations/2026_06_19_000001_create_expense_tables.php
  git commit -m "feat: create migration for expense and expense_categories tables"
  ```

---

### Task 2: Models & Observers

**Files:**
- Create: `app/Models/ExpenseCategory.php`
- Create: `app/Models/Expense.php`
- Modify: `app/Models/CashLedger.php`

- [ ] **Step 1: Create `ExpenseCategory` model**
  Implement the model:
  ```php
  <?php

  namespace App\Models;

  use Illuminate\Database\Eloquent\Factories\HasFactory;
  use Illuminate\Database\Eloquent\Model;
  use Illuminate\Database\Eloquent\Relations\HasMany;

  class ExpenseCategory extends Model
  {
      use HasFactory;

      protected $fillable = [
          'nama',
          'keterangan',
          'is_recurring',
          'hari_jatuh_tempo',
      ];

      protected $casts = [
          'is_recurring' => 'boolean',
          'hari_jatuh_tempo' => 'integer',
      ];

      public function expenses(): HasMany
      {
          return $this->hasMany(Expense::class, 'expense_category_id');
      }
  }
  ```

- [ ] **Step 2: Create `Expense` model with lifecycle hooks**
  Implement the model with hooks to manage `CashLedger` outflows automatically:
  ```php
  <?php

  namespace App\Models;

  use Illuminate\Database\Eloquent\Factories\HasFactory;
  use Illuminate\Database\Eloquent\Model;
  use Illuminate\Database\Eloquent\Relations\BelongsTo;
  use Illuminate\Database\Eloquent\Relations\HasOne;
  use Illuminate\Support\Carbon;

  class Expense extends Model
  {
      use HasFactory;

      protected $fillable = [
          'nomor_pengeluaran',
          'nama',
          'expense_category_id',
          'cash_account_id',
          'amount',
          'catatan',
          'tanggal',
          'user_id',
      ];

      protected $casts = [
          'amount' => 'integer',
          'tanggal' => 'date',
          'expense_category_id' => 'integer',
          'cash_account_id' => 'integer',
          'user_id' => 'integer',
      ];

      public function category(): BelongsTo
      {
          return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
      }

      public function cashAccount(): BelongsTo
      {
          return $this->belongsTo(CashAccount::class);
      }

      public function user(): BelongsTo
      {
          return $this->belongsTo(User::class);
      }

      public function ledger(): HasOne
      {
          return $this->hasOne(CashLedger::class);
      }

      protected static function booted()
      {
          static::creating(function (Expense $expense) {
              if (empty($expense->nomor_pengeluaran)) {
                  $expense->nomor_pengeluaran = 'EXP-' . Carbon::parse($expense->tanggal)->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
              }

              if (empty($expense->nama)) {
                  $categoryName = $expense->category ? $expense->category->nama : ExpenseCategory::find($expense->expense_category_id)->nama;
                  $datePrefix = Carbon::parse($expense->tanggal)->format('dmy');
                  $expense->nama = "{$datePrefix}#{$categoryName}";
              }

              if (empty($expense->user_id) && auth()->check()) {
                  $expense->user_id = auth()->id();
              }
          });

          static::created(function (Expense $expense) {
              $expense->ledger()->create([
                  'cash_account_id' => $expense->cash_account_id,
                  'amount' => -$expense->amount, // Credit outflow (negative)
                  'tipe' => 'credit',
                  'kategori' => 'expense',
              ]);
          });

          static::updating(function (Expense $expense) {
              if ($expense->isDirty(['cash_account_id', 'amount'])) {
                  $expense->ledger()->update([
                      'cash_account_id' => $expense->cash_account_id,
                      'amount' => -$expense->amount,
                  ]);
              }
          });

          static::deleted(function (Expense $expense) {
              $expense->ledger()->delete();
          });
      }
  }
  ```

- [ ] **Step 3: Modify `CashLedger` model to support `expense` relation**
  Add `expense_id` to `$fillable`, `$casts`, and add the `expense` relation:
  ```php
  // Modify app/Models/CashLedger.php: add 'expense_id' to fillable and casts
  // Add relation method:
  public function expense(): BelongsTo
  {
      return $this->belongsTo(Expense::class);
  }
  ```

- [ ] **Step 4: Commit**
  ```bash
  git add app/Models/ExpenseCategory.php app/Models/Expense.php app/Models/CashLedger.php
  git commit -m "feat: implement Expense and ExpenseCategory models with CashLedger hooks"
  ```

---

### Task 3: Spatie Permissions & Seeders

**Files:**
- Modify: `database/seeders/RolePermissionSeeder.php`

- [ ] **Step 1: Add permissions to seeder**
  Insert `'manage_expenses'` and `'view_expenses'` into the `$permissions` array in `RolePermissionSeeder.php`, and assign them to **admin** and **manajer_toko**. Assign `'view_expenses'` to **supervisor** as well.
  ```php
  // In RolePermissionSeeder.php:
  // Add to $permissions array:
  'manage_expenses',
  'view_expenses',

  // Assign to admin (gets all)
  // Assign to manajerRole permissions array:
  'manage_expenses',
  'view_expenses',

  // Assign to supervisorRole permissions array:
  'view_expenses',
  ```

- [ ] **Step 2: Refresh database seed**
  Run: `php artisan db:seed --class=RolePermissionSeeder`
  Expected: Command runs successfully.

- [ ] **Step 3: Commit**
  ```bash
  git add database/seeders/RolePermissionSeeder.php
  git commit -m "feat: add manage_expenses and view_expenses permissions to RolePermissionSeeder"
  ```

---

### Task 4: API Request Validations & Controllers

**Files:**
- Create: `app/Http/Controllers/Api/V1/ExpenseCategoryController.php`
- Create: `app/Http/Controllers/Api/V1/ExpenseController.php`
- Modify: `routes/api.php`

- [ ] **Step 1: Create `ExpenseCategoryController`**
  ```php
  <?php

  namespace App\Http\Controllers\Api\V1;

  use App\Http\Controllers\Controller;
  use App\Models\ExpenseCategory;
  use Illuminate\Http\JsonResponse;
  use Illuminate\Http\Request;

  class ExpenseCategoryController extends Controller
  {
      public function __construct()
      {
          $this->middleware('permission:view_expenses')->only(['index', 'show']);
          $this->middleware('permission:manage_expenses')->only(['store', 'update', 'destroy']);
      }

      public function index(): JsonResponse
      {
          $categories = ExpenseCategory::orderBy('nama')->get();
          return response()->json(['data' => $categories]);
      }

      public function show(int $id): JsonResponse
      {
          $category = ExpenseCategory::find($id);
          if (!$category) {
              return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
          }
          return response()->json(['data' => $category]);
      }

      public function store(Request $request): JsonResponse
      {
          $validated = $request->validate([
              'nama' => ['required', 'string', 'max:255', 'unique:expense_categories,nama'],
              'keterangan' => ['nullable', 'string'],
              'is_recurring' => ['nullable', 'boolean'],
              'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
          ]);

          $category = ExpenseCategory::create($validated);
          return response()->json(['data' => $category], 201);
      }

      public function update(Request $request, int $id): JsonResponse
      {
          $category = ExpenseCategory::find($id);
          if (!$category) {
              return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
          }

          $validated = $request->validate([
              'nama' => ['sometimes', 'required', 'string', 'max:255', "unique:expense_categories,nama,{$id}"],
              'keterangan' => ['nullable', 'string'],
              'is_recurring' => ['nullable', 'boolean'],
              'hari_jatuh_tempo' => ['nullable', 'integer', 'min:1', 'max:31'],
          ]);

          $category->update($validated);
          return response()->json(['data' => $category]);
      }

      public function destroy(int $id): JsonResponse
      {
          $category = ExpenseCategory::find($id);
          if (!$category) {
              return response()->json(['message' => 'Kategori pengeluaran tidak ditemukan.'], 404);
          }

          if ($category->expenses()->exists()) {
              return response()->json(['message' => 'Kategori tidak dapat dihapus karena sudah memiliki data transaksi pengeluaran.'], 422);
          }

          $category->delete();
          return response()->json(['message' => 'Kategori pengeluaran berhasil dihapus.']);
      }
  }
  ```

- [ ] **Step 2: Create `ExpenseController` with filter and alert logic**
  ```php
  <?php

  namespace App\Http\Controllers\Api\V1;

  use App\Http\Controllers\Controller;
  use App\Models\ActivityLog;
  use App\Models\CashAccount;
  use App\Models\Expense;
  use App\Models\ExpenseCategory;
  use Illuminate\Http\JsonResponse;
  use Illuminate\Http\Request;
  use Illuminate\Support\Carbon;
  use Illuminate\Support\Facades\DB;

  class ExpenseController extends Controller
  {
      public function __construct()
      {
          $this->middleware('permission:view_expenses')->only(['index', 'show', 'upcomingDues']);
          $this->middleware('permission:manage_expenses')->only(['store', 'update', 'destroy']);
      }

      public function index(Request $request): JsonResponse
      {
          $query = Expense::with(['category', 'cashAccount', 'user']);

          if ($request->filled('date_start')) {
              $query->whereDate('tanggal', '>=', $request->date_start);
          }
          if ($request->filled('date_end')) {
              $query->whereDate('tanggal', '<=', $request->date_end);
          }
          if ($request->filled('expense_category_id')) {
              $query->where('expense_category_id', $request->expense_category_id);
          }
          if ($request->filled('cash_account_id')) {
              $query->where('cash_account_id', $request->cash_account_id);
          }
          if ($request->filled('search')) {
              $query->where(function ($q) use ($request) {
                  $q->where('nama', 'like', "%{$request->search}%")
                    ->orWhere('nomor_pengeluaran', 'like', "%{$request->search}%");
              });
          }

          $expenses = $query->orderByDesc('tanggal')->orderByDesc('id')->paginate(15);
          return response()->json($expenses);
      }

      public function show(int $id): JsonResponse
      {
          $expense = Expense::with(['category', 'cashAccount', 'user'])->find($id);
          if (!$expense) {
              return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
          }
          return response()->json(['data' => $expense]);
      }

      public function store(Request $request): JsonResponse
      {
          $validated = $request->validate([
              'expense_category_id' => ['required', 'exists:expense_categories,id'],
              'cash_account_id' => ['required', 'exists:cash_accounts,id'],
              'amount' => ['required', 'integer', 'min:1'],
              'nama' => ['nullable', 'string', 'max:255'],
              'catatan' => ['nullable', 'string'],
              'tanggal' => ['required', 'date'],
          ]);

          // Check balance sufficiency
          $account = CashAccount::find($validated['cash_account_id']);
          if ($account->saldo < $validated['amount']) {
              return response()->json([
                  'message' => 'Saldo akun kas tidak mencukupi untuk mencatat pengeluaran ini.',
                  'errors' => ['cash_account_id' => ['Saldo tidak mencukupi.']]
              ], 422);
          }

          $expense = DB::transaction(function () use ($validated) {
              return Expense::create($validated);
          });

          ActivityLog::log(
              'create_expense',
              "Recorded expense '{$expense->nomor_pengeluaran}' with amount: " . number_format($expense->amount)
          );

          return response()->json(['data' => $expense->load('category')], 201);
      }

      public function update(Request $request, int $id): JsonResponse
      {
          $expense = Expense::find($id);
          if (!$expense) {
              return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
          }

          $validated = $request->validate([
              'expense_category_id' => ['sometimes', 'required', 'exists:expense_categories,id'],
              'cash_account_id' => ['sometimes', 'required', 'exists:cash_accounts,id'],
              'amount' => ['sometimes', 'required', 'integer', 'min:1'],
              'nama' => ['nullable', 'string', 'max:255'],
              'catatan' => ['nullable', 'string'],
              'tanggal' => ['sometimes', 'required', 'date'],
          ]);

          // Check balance sufficiency if cash_account_id or amount is changed
          $newAccountId = $validated['cash_account_id'] ?? $expense->cash_account_id;
          $newAmount = $validated['amount'] ?? $expense->amount;

          if ($newAccountId !== $expense->cash_account_id || $newAmount !== $expense->amount) {
              $account = CashAccount::find($newAccountId);
              $availableBalance = $account->saldo;
              if ($newAccountId === $expense->cash_account_id) {
                  $availableBalance += $expense->amount; // Add back old amount for recalculation
              }

              if ($availableBalance < $newAmount) {
                  return response()->json([
                      'message' => 'Saldo akun kas tidak mencukupi untuk memperbarui pengeluaran ini.',
                      'errors' => ['cash_account_id' => ['Saldo tidak mencukupi.']]
                  ], 422);
              }
          }

          DB::transaction(function () use ($expense, $validated) {
              $expense->update($validated);
          });

          ActivityLog::log(
              'update_expense',
              "Updated expense '{$expense->nomor_pengeluaran}'"
          );

          return response()->json(['data' => $expense->load('category')]);
      }

      public function destroy(int $id): JsonResponse
      {
          $expense = Expense::find($id);
          if (!$expense) {
              return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
          }

          DB::transaction(function () use ($expense) {
              $expense->delete();
          });

          ActivityLog::log(
              'delete_expense',
              "Deleted expense '{$expense->nomor_pengeluaran}'"
          );

          return response()->json(['message' => 'Data pengeluaran berhasil dihapus.']);
      }

      public function upcomingDues(): JsonResponse
      {
          $now = Carbon::now();
          $currentMonth = $now->month;
          $currentYear = $now->year;
          $currentDay = $now->day;

          // Fetch recurring categories with a due day set
          $categories = ExpenseCategory::where('is_recurring', true)
              ->whereNotNull('hari_jatuh_tempo')
              ->get();

          $upcoming = [];

          foreach ($categories as $cat) {
              // Check if there is an expense logged for this category in the current month
              $hasPaidThisMonth = Expense::where('expense_category_id', $cat->id)
                  ->whereMonth('tanggal', $currentMonth)
                  ->whereYear('tanggal', $currentYear)
                  ->exists();

              if (!$hasPaidThisMonth) {
                  // Calculate full due date for this month
                  // Handle edge case of months with fewer days (e.g. Feb 30th -> Feb 28th)
                  $dueDay = min($cat->hari_jatuh_tempo, $now->daysInMonth);
                  $dueDate = Carbon::create($currentYear, $currentMonth, $dueDay)->startOfDay();
                  $status = $dueDate->isPast() && !$dueDate->isToday() ? 'overdue' : 'upcoming';
                  $daysLeft = (int) $now->startOfDay()->diffInDays($dueDate, false);

                  $upcoming[] = [
                      'expense_category_id' => $cat->id,
                      'category_name' => $cat->nama,
                      'hari_jatuh_tempo' => $cat->hari_jatuh_tempo,
                      'tanggal_jatuh_tempo' => $dueDate->toDateString(),
                      'status' => $status,
                      'days_left' => $daysLeft,
                  ];
              }
          }

          // Sort by days_left (overdue first, then upcoming closest)
          usort($upcoming, function ($a, $b) {
              return $a['days_left'] <=> $b['days_left'];
          });

          return response()->json(['data' => $upcoming]);
      }
  }
  ```

- [ ] **Step 3: Register API Routes**
  In `routes/api.php`, register the new routes inside the sanctum auth group:
  ```php
  // In routes/api.php inside Route::middleware('auth:sanctum')->group(function () { ... }):
  Route::apiResource('expense-categories', ExpenseCategoryController::class);
  Route::get('expenses/upcoming-dues', [ExpenseController::class, 'upcomingDues']);
  Route::apiResource('expenses', ExpenseController::class);
  ```

- [ ] **Step 4: Commit**
  ```bash
  git add app/Http/Controllers/Api/V1/ExpenseCategoryController.php app/Http/Controllers/Api/V1/ExpenseController.php routes/api.php
  git commit -m "feat: implement HTTP controllers and routes for expenses and category CRUD operations"
  ```

---

### Task 5: Activity Logs & Reporting Integration

**Files:**
- Modify: `app/Http/Controllers/Api/V1/ReportController.php`

- [ ] **Step 1: Integrate Expenses into Summary Report**
  Calculate `total_expenses`, `total_recurring_expenses`, and `total_one_time_expenses` in the summary endpoint:
  ```php
  // In app/Http/Controllers/Api/V1/ReportController.php:
  // In the summary method, calculate:
  $expensesQuery = \App\Models\Expense::whereBetween('tanggal', [$startDate, $endDate]);
  
  $totalExpenses = (int) $expensesQuery->sum('amount');
  
  $totalRecurringExpenses = (int) (clone $expensesQuery)
      ->whereHas('category', function ($q) {
          $q->where('is_recurring', true);
      })->sum('amount');

  $totalOneTimeExpenses = (int) (clone $expensesQuery)
      ->whereHas('category', function ($q) {
          $q->where('is_recurring', false);
      })->sum('amount');

  // Inject into summary response array:
  'total_expenses' => $totalExpenses,
  'total_recurring_expenses' => $totalRecurringExpenses,
  'total_one_time_expenses' => $totalOneTimeExpenses,
  'net_profit' => $grossProfit - $totalExpenses, // update net profit calculation
  ```

- [ ] **Step 2: Integrate Expenses into Chart Histories Report**
  Modify the daily/weekly/monthly query grouping to calculate total expenses in each interval:
  ```php
  // In app/Http/Controllers/Api/V1/ReportController.php chartHistories:
  // E.g., query expenses by interval and map them to the padded carbon dates
  // Merge total expenses into the response chart data.
  ```

- [ ] **Step 3: Commit**
  ```bash
  git add app/Http/Controllers/Api/V1/ReportController.php
  git commit -m "feat: integrate expenses breakdown and net profit in reports summary and chart-histories"
  ```

---

### Task 6: OpenAPI Documentation & Tests

**Files:**
- Modify: `public/openapi.json`
- Create: `tests/Feature/ExpenseCategoryTest.php`
- Create: `tests/Feature/ExpenseManagementTest.php`
- Create: `tests/Feature/ExpenseReportTest.php`

- [ ] **Step 1: Write `ExpenseCategoryTest`**
  Add unit tests validating category CRUD, permissions, unique constraints, and cascade delete blocks.

- [ ] **Step 2: Write `ExpenseManagementTest`**
  Add unit tests validating expense creation, `DDMMYY#Category` auto-naming, `CashLedger` sync, cash balance validation, updates, and deletes. Also test `GET /api/v1/expenses/upcoming-dues` overdue and upcoming days calculations.

- [ ] **Step 3: Write `ExpenseReportTest`**
  Verify summaries and chart history responses calculate correct metrics.

- [ ] **Step 4: Update `public/openapi.json`**
  Document the schemas and endpoints for categories, expenses, and upcoming dues.

- [ ] **Step 5: Run PHPUnit**
  Run: `php artisan test`
  Expected: PASS

- [ ] **Step 6: Commit**
  ```bash
  git add public/openapi.json tests/Feature/ExpenseCategoryTest.php tests/Feature/ExpenseManagementTest.php tests/Feature/ExpenseReportTest.php
  git commit -m "test: add feature tests for expenses and categories, update openapi spec"
  ```
