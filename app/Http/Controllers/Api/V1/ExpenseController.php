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
