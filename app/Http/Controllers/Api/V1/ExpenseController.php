<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ProductionAdditionalCost;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Expense::with(['category', 'cashAccount', 'user']);

        if ($request->filled('date_start')) {
            $query->whereDate('tanggal', '>=', $request->date_start);
        }
        if ($request->filled('date_end')) {
            $query->whereDate('tanggal', '<=', $request->date_end);
        }
        if ($request->filled('expense_category_uid')) {
            $query->where('expense_category_uid', $request->expense_category_uid);
        }
        if ($request->filled('cash_account_uid')) {
            $query->where('cash_account_uid', $request->cash_account_uid);
        }
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('nama', 'like', "%{$request->search}%")
                    ->orWhere('nomor_pengeluaran', 'like', "%{$request->search}%");
            });
        }

        $expenses = $query->orderByDesc('tanggal')->orderByDesc('uid')->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($expenses);
    }

    public function show(string $expense_uid): JsonResponse
    {
        $expense = Expense::with(['category', 'cashAccount', 'user'])->find($expense_uid);
        if (! $expense) {
            return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $expense]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expense_category_uid' => ['required', 'exists:expense_categories,uid'],
            'cash_account_uid' => ['required', 'exists:cash_accounts,uid'],
            'amount' => ['required', 'integer', 'min:1'],
            'nama' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string'],
            'tanggal' => ['required', 'date'],
        ]);

        $account = CashAccount::find($validated['cash_account_uid']);
        if ($account && $account->tipe === 'register') {
            throw ValidationException::withMessages([
                'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk pengeluaran global. Gunakan Kas Utama atau fitur Cash Out di Laci Kasir.'],
            ]);
        }

        $expense = DB::transaction(function () use ($validated) {
            // Check balance sufficiency inside transaction with lock
            $account = CashAccount::where('uid', $validated['cash_account_uid'])->lockForUpdate()->first();
            if ($account->saldo < $validated['amount']) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk mencatat pengeluaran ini.'],
                ]);
            }

            return Expense::create($validated);
        });

        ActivityLog::log(
            'create_expense',
            "Recorded expense '{$expense->nomor_pengeluaran}' with amount: ".number_format($expense->amount)
        );

        return response()->json(['data' => $expense->load('category')], 201);
    }

    public function update(Request $request, string $expense_uid): JsonResponse
    {
        $expense = Expense::find($expense_uid);
        if (! $expense) {
            return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($expense);

        if (ProductionAdditionalCost::where('expense_uid', $expense->uid)->exists()) {
            return response()->json([
                'message' => 'Pengeluaran ini dibuat otomatis dari transaksi Produksi. Silakan ubah atau batalkan (void) dari menu Produksi agar stok, kas, dan jurnal tetap sinkron.',
            ], 422);
        }

        $validated = $request->validate([
            'expense_category_uid' => ['sometimes', 'required', 'exists:expense_categories,uid'],
            'cash_account_uid' => ['sometimes', 'required', 'exists:cash_accounts,uid'],
            'amount' => ['sometimes', 'required', 'integer', 'min:1'],
            'nama' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string'],
            'tanggal' => ['sometimes', 'required', 'date'],
        ]);

        if (isset($validated['cash_account_uid'])) {
            $account = CashAccount::find($validated['cash_account_uid']);
            if ($account && $account->tipe === 'register') {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk pengeluaran global. Gunakan Kas Utama atau fitur Cash Out di Laci Kasir.'],
                ]);
            }
        }

        $expense = DB::transaction(function () use ($expense, $validated) {
            // Check balance sufficiency if cash_account_uid or amount is changed
            $newAccountId = $validated['cash_account_uid'] ?? $expense->cash_account_uid;
            $newAmount = $validated['amount'] ?? $expense->amount;

            if ($newAccountId !== $expense->cash_account_uid || $newAmount !== $expense->amount) {
                $account = CashAccount::where('uid', $newAccountId)->lockForUpdate()->first();
                $availableBalance = $account->saldo;

                if ($newAccountId === $expense->cash_account_uid) {
                    $availableBalance += $expense->amount; // Add back old amount for recalculation
                }

                if ($availableBalance < $newAmount) {
                    throw ValidationException::withMessages([
                        'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk memperbarui pengeluaran ini.'],
                    ]);
                }
            }

            $expense->update($validated);

            return $expense;
        });

        ActivityLog::log(
            'update_expense',
            "Updated expense '{$expense->nomor_pengeluaran}'"
        );

        return response()->json(['data' => $expense->load('category')]);
    }

    public function destroy(Request $request, string $expense_uid): JsonResponse
    {
        $expense = Expense::find($expense_uid);
        if (! $expense) {
            return response()->json(['message' => 'Data pengeluaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($expense);

        if ($expense->status === 'void') {
            return response()->json(['message' => 'Pengeluaran sudah dalam status batal (void).'], 422);
        }

        if (ProductionAdditionalCost::where('expense_uid', $expense->uid)->exists()) {
            return response()->json([
                'message' => 'Pengeluaran ini dibuat otomatis dari transaksi Produksi. Silakan ubah atau batalkan (void) dari menu Produksi agar stok, kas, dan jurnal tetap sinkron.',
            ], 422);
        }

        $oldData = $expense->toArray();

        DB::transaction(function () use ($expense, $request) {
            $expense->update([
                'status' => 'void',
                'catatan_void' => $request->input('alasan') ?? 'Voided by user',
                'void_by_uid' => $request->user()->uid,
                'voided_at' => now(),
            ]);
        });

        ActivityLog::log(
            'void_expense',
            "Expense '{$expense->nama}' was voided.",
            $expense,
            ['old' => $oldData, 'new' => $expense->toArray()]
        );

        return response()->json(['data' => $expense->load('category'), 'message' => 'Pengeluaran berhasil dibatalkan (void).']);
    }

    public function upcomingDues(): JsonResponse
    {
        $now = Carbon::now();
        $currentMonth = $now->month;
        $currentYear = $now->year;

        // Fetch recurring categories with a due day set
        $categories = ExpenseCategory::where('is_recurring', true)
            ->whereNotNull('hari_jatuh_tempo')
            ->get();

        $upcoming = [];

        // ponytail: cek sekali utk semua kategori yg sdh bayar bulan ini (1 query),
        // hindari exists() per kategori di dalam loop.
        $paidThisMonth = Expense::whereIn('expense_category_uid', $categories->pluck('uid')->all())
            ->whereMonth('tanggal', $currentMonth)
            ->whereYear('tanggal', $currentYear)
            ->pluck('expense_category_uid')
            ->unique();

        foreach ($categories as $cat) {
            if ($paidThisMonth->contains($cat->uid)) {
                continue;
            }

            // Calculate full due date for this month
            // Handle edge case of months with fewer days (e.g. Feb 30th -> Feb 28th)
            $dueDay = min($cat->hari_jatuh_tempo, $now->daysInMonth);
            $dueDate = Carbon::create($currentYear, $currentMonth, $dueDay)->startOfDay();
            $status = $dueDate->isPast() && ! $dueDate->isToday() ? 'overdue' : 'upcoming';
            $daysLeft = (int) $now->startOfDay()->diffInDays($dueDate, false);

            $upcoming[] = [
                'expense_category_uid' => $cat->uid,
                'category_name' => $cat->nama,
                'hari_jatuh_tempo' => $cat->hari_jatuh_tempo,
                'tanggal_jatuh_tempo' => $dueDate->toDateString(),
                'status' => $status,
                'days_left' => $daysLeft,
            ];
        }

        // Sort by days_left (overdue first, then upcoming closest)
        usort($upcoming, function ($a, $b) {
            return $a['days_left'] <=> $b['days_left'];
        });

        return response()->json(['data' => $upcoming]);
    }
}
