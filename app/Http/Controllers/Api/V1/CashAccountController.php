<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashAccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $accounts = CashAccount::all();
        return $this->responseSuccess($accounts, 'Daftar akun kas berhasil dimuat.');
    }

    public function debit(Request $request, int $id): JsonResponse
    {
        $account = CashAccount::findOrFail($id);

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'kategori' => ['nullable', 'string', 'max:50'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = (int) $validated['amount'];
        $kategori = $validated['kategori'] ?? 'debit_manual';
        $catatan = $validated['catatan'] ?? null;

        DB::transaction(function () use ($account, $amount, $kategori, $catatan) {
            CashLedger::create([
                'cash_account_id' => $account->id,
                'amount' => $amount,
                'tipe' => 'inflow',
                'kategori' => $kategori,
            ]);

            ActivityLog::log(
                'debit_cash_account',
                "Debit manual sebesar Rp " . number_format($amount, 0, ',', '.') . " pada akun kas {$account->nama}.",
                $account,
                [
                    'amount' => $amount,
                    'kategori' => $kategori,
                    'catatan' => $catatan,
                ]
            );
        });

        return $this->responseSuccess($account->fresh(), 'Debit akun kas berhasil dicatat.');
    }

    public function credit(Request $request, int $id): JsonResponse
    {
        $account = CashAccount::findOrFail($id);

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'kategori' => ['nullable', 'string', 'max:50'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = (int) $validated['amount'];
        $kategori = $validated['kategori'] ?? 'credit_manual';
        $catatan = $validated['catatan'] ?? null;

        if ($amount > $account->saldo) {
            throw ValidationException::withMessages([
                'amount' => ['Nominal credit melebihi saldo kas yang tersedia.'],
            ]);
        }

        DB::transaction(function () use ($account, $amount, $kategori, $catatan) {
            CashLedger::create([
                'cash_account_id' => $account->id,
                'amount' => -$amount,
                'tipe' => 'outflow',
                'kategori' => $kategori,
            ]);

            ActivityLog::log(
                'credit_cash_account',
                "Kredit manual sebesar Rp " . number_format($amount, 0, ',', '.') . " pada akun kas {$account->nama}.",
                $account,
                [
                    'amount' => $amount,
                    'kategori' => $kategori,
                    'catatan' => $catatan,
                ]
            );
        });

        return $this->responseSuccess($account->fresh(), 'Kredit akun kas berhasil dicatat.');
    }

    public function transfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_account_id' => ['required', 'integer', 'exists:cash_accounts,id'],
            'to_account_id' => ['required', 'integer', 'exists:cash_accounts,id', 'different:from_account_id'],
            'amount' => ['required', 'integer', 'min:1'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $fromAccountId = (int) $validated['from_account_id'];
        $toAccountId = (int) $validated['to_account_id'];
        $amount = (int) $validated['amount'];
        $catatan = $validated['catatan'] ?? null;

        $fromAccount = CashAccount::findOrFail($fromAccountId);
        $toAccount = CashAccount::findOrFail($toAccountId);

        if ($amount > $fromAccount->saldo) {
            throw ValidationException::withMessages([
                'amount' => ['Nominal transfer melebihi saldo kas pengirim yang tersedia.'],
            ]);
        }

        DB::transaction(function () use ($fromAccount, $toAccount, $amount, $catatan) {
            // Outflow from source account
            CashLedger::create([
                'cash_account_id' => $fromAccount->id,
                'amount' => -$amount,
                'tipe' => 'transfer',
                'kategori' => 'transfer_manual',
            ]);

            // Inflow to target account
            CashLedger::create([
                'cash_account_id' => $toAccount->id,
                'amount' => $amount,
                'tipe' => 'transfer',
                'kategori' => 'transfer_manual',
            ]);

            ActivityLog::log(
                'transfer_cash',
                "Transfer saldo sebesar Rp " . number_format($amount, 0, ',', '.') . " dari akun kas {$fromAccount->nama} ke {$toAccount->nama}.",
                $fromAccount,
                [
                    'from_account_id' => $fromAccount->id,
                    'to_account_id' => $toAccount->id,
                    'amount' => $amount,
                    'catatan' => $catatan,
                ]
            );
        });

        return $this->responseSuccess([
            'from_account' => $fromAccount->fresh(),
            'to_account' => $toAccount->fresh(),
        ], 'Transfer saldo akun kas berhasil dicatat.');
    }
}
