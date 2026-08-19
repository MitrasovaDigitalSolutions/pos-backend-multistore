<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashDrawerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CashDrawerSession::query()->with(['user', 'closedBy']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('user_uid')) {
            $query->where('user_uid', $request->input('user_uid'));
        }

        if ($request->filled('from')) {
            $query->whereDate('opened_at', '>=', $request->date('from')->toDateString());
        }

        if ($request->filled('to')) {
            $query->whereDate('opened_at', '<=', $request->date('to')->toDateString());
        }

        $sortBy = $request->input('sort_by', 'opened_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['opened_at', 'closed_at', 'expected_cash', 'difference', 'status'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->latest('opened_at');
        }

        return $this->responsePaginated($query->paginate($request->integer('per_page', 15)));
    }

    public function current(Request $request): JsonResponse
    {
        $session = CashDrawerSession::query()
            ->with([
                'movements' => fn ($query) => $query->latest()->limit(25),
                'user',
                'transactions' => fn ($query) => $query->whereIn('metode_pembayaran', ['card', 'debt', 'split'])->latest()
            ])
            ->open()
            ->where('user_uid', $request->user()->uid)
            ->first();

        return $this->responseSuccess($session, 'Status cash drawer berhasil dimuat.');
    }

    public function show(Request $request, CashDrawerSession $session_uid): JsonResponse
    {
        StoreContext::assertOwns($session_uid);
        $this->authorizeView($session_uid, $request->user());

        return $this->responseSuccess(
            $session_uid->load(['user', 'closedBy', 'movements.user', 'transactions.items']),
            'Detail cash drawer berhasil dimuat.'
        );
    }

    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opening_balance' => ['required', 'integer', 'min:0'],
            'opening_note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = DB::transaction(function () use ($validated, $request) {
            $user = $request->user();

            $existingSession = CashDrawerSession::query()
                ->open()
                ->where('user_uid', $user->uid)
                ->lockForUpdate()
                ->first();

            if ($existingSession) {
                throw ValidationException::withMessages([
                    'cash_drawer' => ['Masih ada cash drawer yang sedang terbuka untuk kasir ini.'],
                ]);
            }

            $openingBalance = (int) $validated['opening_balance'];

            $session = CashDrawerSession::create([
                'store_uid' => StoreContext::uid(),
                'user_uid' => $user->uid,
                'opening_balance' => $openingBalance,
                'expected_cash' => $openingBalance,
                'status' => 'open',
                'opening_note' => $validated['opening_note'] ?? null,
                'opened_at' => now(),
            ]);

            $session->recordMovement(
                'opening',
                $openingBalance,
                0,
                $openingBalance,
                $user,
                $validated['opening_note'] ?? 'Saldo awal cash drawer.'
            );

            if ($openingBalance > 0) {
                $mainAccount = CashAccount::where('uid', $this->getMainCashAccountUid())->lockForUpdate()->first();
                if ($mainAccount && $mainAccount->saldo < $openingBalance) {
                    throw ValidationException::withMessages([
                        'opening_balance' => ['Saldo Kas Utama tidak mencukupi untuk membuka drawer dengan nominal ini.']
                    ]);
                }

                CashLedger::create([
                    'cash_account_uid' => $this->getMainCashAccountUid(),
                    'amount' => -$openingBalance,
                    'tipe' => 'transfer',
                    'kategori' => 'cash_drawer_open',
                    'cash_drawer_session_uid' => $session->uid,
                ]);
                CashLedger::create([
                    'cash_account_uid' => $this->getRegisterCashAccountUid(),
                    'amount' => $openingBalance,
                    'tipe' => 'transfer',
                    'kategori' => 'cash_drawer_open',
                    'cash_drawer_session_uid' => $session->uid,
                ]);
            }

            return $session->load(['user', 'movements']);
        });

        ActivityLog::log('open_cash_drawer', "Cash drawer #{$session->uid} was opened.", $session, [
            'opening_balance' => $session->opening_balance,
        ]);

        return $this->responseSuccess($session, 'Cash drawer berhasil dibuka.', 201);
    }

    public function cashIn(Request $request, CashDrawerSession $session_uid): JsonResponse
    {
        StoreContext::assertOwns($session_uid);
        $this->abortUnlessCashInOutAllowed();

        $session = $session_uid;
        $validated = $request->validate([
            'uid' => ['nullable', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = DB::transaction(function () use ($validated, $request, $session) {
            $lockedSession = $this->lockOpenSession($session);
            $this->authorizeOperate($lockedSession, $request->user());

            // Idempotency: retry offline sync dengan uid sama tidak boleh double-process.
            if (! empty($validated['uid'])) {
                $alreadyProcessed = CashDrawerMovement::withoutGlobalScopes()
                    ->where('reference_uid', $validated['uid'])
                    ->exists();
                if ($alreadyProcessed) {
                    return $lockedSession->fresh(['user', 'movements']);
                }
            }

            $amount = (int) $validated['amount'];
            $balanceBefore = $lockedSession->expected_cash;
            $balanceAfter = $balanceBefore + $amount;

            $lockedSession->update([
                'expected_cash' => $balanceAfter,
                'cash_in_total' => $lockedSession->cash_in_total + $amount,
            ]);

            $movement = $lockedSession->recordMovement(
                'cash_in',
                $amount,
                $balanceBefore,
                $balanceAfter,
                $request->user(),
                $validated['note'] ?? null,
                $validated['uid'] ?? null,
                'cash_in'
            );

            // Double-entry transfer: Kas Utama -> Kas Kasir
            $mainAccount = CashAccount::where('uid', $this->getMainCashAccountUid())->lockForUpdate()->first();
            if ($mainAccount && $mainAccount->saldo < $amount) {
                throw ValidationException::withMessages([
                    'amount' => ['Saldo Kas Utama tidak mencukupi untuk cash in.']
                ]);
            }

            CashLedger::create([
                'cash_account_uid' => $mainAccount->uid ?? $this->getMainCashAccountUid(),
                'amount' => -$amount,
                'tipe' => 'transfer',
                'kategori' => 'cash_in',
                'cash_drawer_session_uid' => $lockedSession->uid,
                'cash_drawer_movement_uid' => $movement->uid,
            ]);
            CashLedger::create([
                'cash_account_uid' => $this->getRegisterCashAccountUid(),
                'amount' => $amount,
                'tipe' => 'transfer',
                'kategori' => 'cash_in',
                'cash_drawer_session_uid' => $lockedSession->uid,
                'cash_drawer_movement_uid' => $movement->uid,
            ]);

            return $lockedSession->fresh(['user', 'movements']);
        });

        ActivityLog::log('cash_drawer_cash_in', "Cash drawer #{$session->uid} received cash in.", $session, [
            'amount' => (int) $validated['amount'],
        ]);

        return $this->responseSuccess($session, 'Cash in berhasil dicatat.');
    }

    public function cashOut(Request $request, CashDrawerSession $session_uid): JsonResponse
    {
        StoreContext::assertOwns($session_uid);
        $this->abortUnlessCashInOutAllowed();

        $session = $session_uid;
        $validated = $request->validate([
            'uid' => ['nullable', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:500'],
            'expense_category_uid' => ['nullable', 'string', 'exists:expense_categories,uid'],
        ]);

        $session = DB::transaction(function () use ($validated, $request, $session) {
            $lockedSession = $this->lockOpenSession($session);
            $this->authorizeOperate($lockedSession, $request->user());

            // Idempotency: retry offline sync dengan uid sama tidak boleh double-process.
            if (! empty($validated['uid'])) {
                $alreadyProcessed = CashDrawerMovement::withoutGlobalScopes()
                    ->where('reference_uid', $validated['uid'])
                    ->exists();
                if ($alreadyProcessed) {
                    return $lockedSession->fresh(['user', 'movements']);
                }
            }

            $amount = (int) $validated['amount'];
            $balanceBefore = $lockedSession->expected_cash;

            if ($amount > $balanceBefore) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal cash out melebihi saldo kas yang diharapkan.'],
                ]);
            }

            $balanceAfter = $balanceBefore - $amount;

            $lockedSession->update([
                'expected_cash' => $balanceAfter,
                'cash_out_total' => $lockedSession->cash_out_total + $amount,
            ]);

            $movement = $lockedSession->recordMovement(
                'cash_out',
                $amount,
                $balanceBefore,
                $balanceAfter,
                $request->user(),
                $validated['note'],
                $validated['uid'] ?? null,
                'cash_out'
            );

            // Get or create expense category
            $expenseCategoryUid = $validated['expense_category_uid'] ?? null;
            if (empty($expenseCategoryUid)) {
                $defaultCategory = ExpenseCategory::firstOrCreate(
                    ['nama' => 'Pengeluaran Kasir'],
                    ['keterangan' => 'Pengeluaran default dari Kasir (Cash Out)']
                );
                $expenseCategoryUid = $defaultCategory->uid;
            }

            // Always create the Expense (this automatically generates the related CashLedger in model booted event)
            $expense = Expense::create([
                'expense_category_uid' => $expenseCategoryUid,
                'cash_account_uid' => $this->getRegisterCashAccountUid(),
                'amount' => $amount,
                'nama' => substr($validated['note'], 0, 255),
                'catatan' => $validated['note'],
                'tanggal' => now()->toDateString(),
                'user_uid' => $request->user()->uid,
            ]);

            // Link movement to the new expense reference
            $movement->update([
                'reference_type' => Expense::class,
                'reference_uid' => $expense->uid,
            ]);

            // Map the auto-generated CashLedger row to the cash drawer shift/movement
            if ($expense->ledger) {
                $expense->ledger->update([
                    'kategori' => 'cash_out',
                    'cash_drawer_session_uid' => $lockedSession->uid,
                    'cash_drawer_movement_uid' => $movement->uid,
                ]);
            }

            return $lockedSession->fresh(['user', 'movements']);
        });

        ActivityLog::log('cash_drawer_cash_out', "Cash drawer #{$session->uid} paid cash out.", $session, [
            'amount' => (int) $validated['amount'],
        ]);

        return $this->responseSuccess($session, 'Cash out berhasil dicatat.');
    }

    public function close(Request $request, CashDrawerSession $session_uid): JsonResponse
    {
        StoreContext::assertOwns($session_uid);

        $session = $session_uid;
        $validated = $request->validate([
            'actual_closing_balance' => ['required', 'integer', 'min:0'],
            'closing_note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = DB::transaction(function () use ($validated, $request, $session) {
            $lockedSession = $this->lockOpenSession($session);
            $this->authorizeOperate($lockedSession, $request->user());

            $actualClosingBalance = (int) $validated['actual_closing_balance'];
            $expectedCash = $lockedSession->expected_cash;
            $difference = $actualClosingBalance - $expectedCash;

            $lockedSession->update([
                'actual_closing_balance' => $actualClosingBalance,
                'difference' => $difference,
                'status' => 'closed',
                'closing_note' => $validated['closing_note'] ?? null,
                'closed_at' => now(),
                'closed_by_uid' => $request->user()->uid,
            ]);

            $movement = $lockedSession->recordMovement(
                'close',
                $actualClosingBalance,
                $expectedCash,
                $actualClosingBalance,
                $request->user(),
                $validated['closing_note'] ?? 'Cash drawer ditutup.'
            );

            // 1. Transfer actualClosingBalance from Kas Kasir to Kas Utama
            if ($actualClosingBalance > 0) {
                CashLedger::create([
                    'cash_account_uid' => $this->getRegisterCashAccountUid(),
                    'amount' => -$actualClosingBalance,
                    'tipe' => 'transfer',
                    'kategori' => 'cash_drawer_close',
                    'cash_drawer_session_uid' => $lockedSession->uid,
                    'cash_drawer_movement_uid' => $movement->uid,
                ]);
                CashLedger::create([
                    'cash_account_uid' => $this->getMainCashAccountUid(),
                    'amount' => $actualClosingBalance,
                    'tipe' => 'transfer',
                    'kategori' => 'cash_drawer_close',
                    'cash_drawer_session_uid' => $lockedSession->uid,
                    'cash_drawer_movement_uid' => $movement->uid,
                ]);
            }

            // 2. Shortage or Overage adjustment on Kas Kasir
            if ($difference < 0) {
                CashLedger::create([
                    'cash_account_uid' => $this->getRegisterCashAccountUid(),
                    'amount' => $difference, // negative amount
                    'tipe' => 'outflow',
                    'kategori' => 'shortage',
                    'cash_drawer_session_uid' => $lockedSession->uid,
                    'cash_drawer_movement_uid' => $movement->uid,
                ]);
            } elseif ($difference > 0) {
                CashLedger::create([
                    'cash_account_uid' => $this->getRegisterCashAccountUid(),
                    'amount' => $difference, // positive amount
                    'tipe' => 'inflow',
                    'kategori' => 'overage',
                    'cash_drawer_session_uid' => $lockedSession->uid,
                    'cash_drawer_movement_uid' => $movement->uid,
                ]);
            }

            return $lockedSession->fresh(['user', 'closedBy', 'movements']);
        });

        ActivityLog::log('close_cash_drawer', "Cash drawer #{$session->uid} was closed.", $session, [
            'expected_cash' => $session->expected_cash,
            'actual_closing_balance' => (int) $validated['actual_closing_balance'],
            'difference' => $session->difference,
        ]);

        return $this->responseSuccess($session, 'Cash drawer berhasil ditutup.');
    }
    public function printStrukSetoranKasir(Request $request, CashDrawerSession $session_uid)
    {
        StoreContext::assertOwns($session_uid);
        $this->authorizeView($session_uid, $request->user());

        $session = $session_uid->load('user');

        $appSetting = AppSetting::query()
            ->whereIn('key', ['app_name', 'app_address', 'app_phone'])
            ->pluck('value', 'key');

        return [
            'session' => $session,
            'waktu' => now(),
            'app_setting' => $appSetting,
        ];
    }

    private function lockOpenSession(CashDrawerSession $session): CashDrawerSession
    {
        $lockedSession = CashDrawerSession::query()
            ->whereKey($session->uid)
            ->lockForUpdate()
            ->first();

        if (!$lockedSession || $lockedSession->status !== 'open') {
            throw ValidationException::withMessages([
                'cash_drawer' => ['Cash drawer tidak ditemukan atau sudah ditutup.'],
            ]);
        }

        return $lockedSession;
    }

    private function authorizeOperate(CashDrawerSession $session, User $user): void
    {
        if ($session->user_uid === $user->uid || $user->can('manage_cash_drawer')) {
            return;
        }

        abort(403, 'Anda tidak memiliki akses ke cash drawer ini.');
    }

    private function authorizeView(CashDrawerSession $session, User $user): void
    {
        if ($session->user_uid === $user->uid || $user->can('view_cash_drawer')) {
            return;
        }

        abort(403, 'Anda tidak memiliki akses ke cash drawer ini.');
    }

    private function abortUnlessCashInOutAllowed(): void
    {
        if (!StoreContext::enabled()) {
            return;
        }

        $allowed = AppSetting::withoutGlobalScope('store')
            ->where('key', AppSetting::CASH_IN_OUT_ENABLED)
            ->value('value') ?? 'true';

        abort_unless($allowed === 'true', 403, 'Pencatatan cash in / cash out tidak diizinkan.');
    }

    private function getRegisterCashAccountUid(): string
    {
        return AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
    }

    private function getMainCashAccountUid(): string
    {
        return AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
    }
}

