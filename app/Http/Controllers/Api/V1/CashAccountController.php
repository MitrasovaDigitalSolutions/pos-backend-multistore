<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashAccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CashAccount::query();

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('tipe')) {
            $types = explode(',', $request->string('tipe'));
            $query->whereIn('tipe', array_map('trim', $types));
        }

        $accounts = $query->get();
        return $this->responseSuccess($accounts, 'Daftar akun kas berhasil dimuat.');
    }

    public function show(string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        StoreContext::assertOwns($account);
        return $this->responseSuccess($account, 'Detail akun kas berhasil dimuat.');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'tipe' => ['required', 'string', 'in:cash,bank,register'],
            'nomor_rekening' => ['nullable', 'string', 'max:50'],
            'deskripsi' => ['nullable', 'string', 'max:500'],
            'saldo_awal' => ['nullable', 'integer', 'min:0'],
        ]);

        $saldoAwal = (int) ($validated['saldo_awal'] ?? 0);

        $account = DB::transaction(function () use ($validated, $saldoAwal) {
            $storeUid = StoreContext::uid();
            
            $accountData = [
                'nama' => $validated['nama'],
                'tipe' => $validated['tipe'],
                'nomor_rekening' => $validated['nomor_rekening'] ?? null,
                'deskripsi' => $validated['deskripsi'] ?? null,
                'saldo' => 0,
                'is_active' => true,
            ];

            if ($storeUid) {
                $accountData['store_uid'] = $storeUid;
            }

            $cashAccount = CashAccount::create($accountData);

            if ($saldoAwal > 0) {
                CashLedger::create([
                    'store_uid' => $cashAccount->store_uid,
                    'cash_account_uid' => $cashAccount->uid,
                    'amount' => $saldoAwal,
                    'tipe' => 'inflow',
                    'kategori' => 'saldo_awal',
                ]);
            }

            ActivityLog::log(
                'create_cash_account',
                "Membuat akun kas '{$cashAccount->nama}' dengan saldo awal Rp " . number_format($saldoAwal, 0, ',', '.'),
                $cashAccount
            );

            return $cashAccount;
        });

        return $this->responseSuccess($account->fresh(), 'Akun kas berhasil dibuat.', 201);
    }

    public function update(Request $request, string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        StoreContext::assertOwns($account);

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255'],
            'tipe' => ['sometimes', 'required', 'string', 'in:cash,bank,register'],
            'nomor_rekening' => ['nullable', 'string', 'max:50'],
            'deskripsi' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $account->update($validated);

        ActivityLog::log(
            'update_cash_account',
            "Memperbarui akun kas '{$account->nama}'.",
            $account
        );

        return $this->responseSuccess($account->fresh(), 'Akun kas berhasil diperbarui.');
    }

    public function destroy(string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        StoreContext::assertOwns($account);

        // Guard 1: reject if system keys match
        $registerUid = \App\Models\AppSetting::getValue(\App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID);
        $mainUid = \App\Models\AppSetting::getValue(\App\Models\AppSetting::CASH_ACCOUNT_MAIN_UID);
        $bankUid = \App\Models\AppSetting::getValue(\App\Models\AppSetting::CASH_ACCOUNT_BANK_UID);

        if (in_array($account->uid, array_filter([$registerUid, $mainUid, $bankUid]), true)) {
            throw ValidationException::withMessages([
                'cash_account' => ['Akun kas sistem tidak dapat dihapus.'],
            ]);
        }

        // Guard 2: reject if saldo !== 0
        if ($account->saldo !== 0) {
            throw ValidationException::withMessages([
                'cash_account' => ['Akun kas tidak dapat dihapus karena masih memiliki saldo.'],
            ]);
        }

        // Guard 3: reject if CashLedger exists
        if (CashLedger::where('cash_account_uid', $account->uid)->exists()) {
            throw ValidationException::withMessages([
                'cash_account' => ['Akun kas tidak dapat dihapus karena sudah memiliki riwayat transaksi.'],
            ]);
        }

        $nama = $account->nama;
        $account->delete();

        ActivityLog::log(
            'delete_cash_account',
            "Menghapus akun kas '{$nama}'."
        );

        return $this->responseSuccess(null, 'Akun kas berhasil dihapus.');
    }

    public function debit(Request $request, string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        StoreContext::assertOwns($account);

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'kategori' => ['nullable', 'string', 'max:50'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'chart_of_account_uid' => ['nullable', 'string', 'exists:chart_of_accounts,uid'],
        ]);

        $amount = (int) $validated['amount'];
        $kategori = $validated['kategori'] ?? 'debit_manual';
        $catatan = $validated['catatan'] ?? null;
        $chartOfAccountUid = $validated['chart_of_account_uid'] ?? null;

        DB::transaction(function () use ($account, $amount, $kategori, $catatan, $chartOfAccountUid) {
            CashLedger::create([
                'cash_account_uid' => $account->uid,
                'amount' => $amount,
                'tipe' => 'inflow',
                'kategori' => $kategori,
                'chart_of_account_uid' => $chartOfAccountUid,
            ]);

            ActivityLog::log(
                'debit_cash_account',
                "Debit kas manual '{$account->nama}' sejumlah Rp " . number_format($amount, 0, ',', '.'),
                $account,
                [
                    'amount' => $amount,
                    'kategori' => $kategori,
                    'catatan' => $catatan,
                    'chart_of_account_uid' => $chartOfAccountUid,
                ]
            );
        });

        return $this->responseSuccess($account->fresh(), 'Debit akun kas berhasil dicatat.');
    }

    public function credit(Request $request, string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        StoreContext::assertOwns($account);

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'kategori' => ['nullable', 'string', 'max:50'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'chart_of_account_uid' => ['nullable', 'string', 'exists:chart_of_accounts,uid'],
        ]);

        $amount = (int) $validated['amount'];
        $kategori = $validated['kategori'] ?? 'credit_manual';
        $catatan = $validated['catatan'] ?? null;
        $chartOfAccountUid = $validated['chart_of_account_uid'] ?? null;

        DB::transaction(function () use ($cash_account_uid, $amount, $kategori, $catatan, $chartOfAccountUid) {
            $account = CashAccount::where('uid', $cash_account_uid)->lockForUpdate()->firstOrFail();

            if ($amount > $account->saldo) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal credit melebihi saldo kas yang tersedia.'],
                ]);
            }

            CashLedger::create([
                'cash_account_uid' => $account->uid,
                'amount' => -$amount,
                'tipe' => 'outflow',
                'kategori' => $kategori,
                'chart_of_account_uid' => $chartOfAccountUid,
            ]);

            ActivityLog::log(
                'credit_cash_account',
                "Kredit manual sebesar Rp " . number_format($amount, 0, ',', '.') . " pada akun kas {$account->nama}.",
                $account,
                [
                    'amount' => $amount,
                    'kategori' => $kategori,
                    'catatan' => $catatan,
                    'chart_of_account_uid' => $chartOfAccountUid,
                ]
            );
        });

        return $this->responseSuccess($account->fresh(), 'Kredit akun kas berhasil dicatat.');
    }

    public function transfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_account_uid' => ['required', 'string', 'exists:cash_accounts,uid'],
            'to_account_uid' => ['required', 'string', 'exists:cash_accounts,uid', 'different:from_account_uid'],
            'amount' => ['required', 'integer', 'min:1'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = (int) $validated['amount'];
        $catatan = $validated['catatan'] ?? null;

        $uids = [$validated['from_account_uid'], $validated['to_account_uid']];
        sort($uids); // Sort to prevent deadlocks

        $accounts = DB::transaction(function () use ($validated, $amount, $catatan, $uids) {
            $accounts = CashAccount::whereIn('uid', $uids)->lockForUpdate()->get()->keyBy('uid');
            
            $fromAccount = $accounts->get($validated['from_account_uid']);
            $toAccount = $accounts->get($validated['to_account_uid']);

            if (!$fromAccount || !$toAccount) {
                abort(404, 'Akun kas tidak ditemukan.');
            }

            StoreContext::assertOwns($fromAccount);
            StoreContext::assertOwns($toAccount);

            if ($amount > $fromAccount->saldo) {
                throw ValidationException::withMessages([
                    'amount' => ['Nominal transfer melebihi saldo kas pengirim yang tersedia.'],
                ]);
            }

            // Outflow from source account
            $fromLedger = CashLedger::create([
                'cash_account_uid' => $fromAccount->uid,
                'amount' => -$amount,
                'tipe' => 'transfer',
                'kategori' => 'transfer_manual',
            ]);

            // Inflow to target account
            CashLedger::create([
                'cash_account_uid' => $toAccount->uid,
                'amount' => $amount,
                'tipe' => 'transfer',
                'kategori' => 'transfer_manual',
            ]);
            app(LedgerPostingService::class)->postTransfer($fromAccount, $toAccount, $amount, $fromLedger->uid);

            ActivityLog::log(
                'transfer_cash',
                "Transfer saldo sebesar Rp " . number_format($amount, 0, ',', '.') . " dari akun kas {$fromAccount->nama} ke {$toAccount->nama}.",
                $fromAccount,
                [
                    'from_account_uid' => $fromAccount->uid,
                    'to_account_uid' => $toAccount->uid,
                    'amount' => $amount,
                    'catatan' => $catatan,
                ]
            );

            return [
                'from_account' => $fromAccount->fresh(),
                'to_account' => $toAccount->fresh(),
            ];
        });

        return $this->responseSuccess($accounts, 'Transfer saldo akun kas berhasil dicatat.');
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $query = $this->getLedgerQuery($request);
        $movements = $query->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($movements);
    }

    public function accountCashFlow(Request $request, string $cash_account_uid): JsonResponse
    {
        $account = CashAccount::findOrFail($cash_account_uid);
        $query = $this->getLedgerQuery($request, $account->uid);
        $movements = $query->paginate($request->integer('per_page', 15));
        return $this->responsePaginated($movements);
    }

    private function getLedgerQuery(Request $request, ?string $accountId = null)
    {
        $query = CashLedger::query()->with([
            'cashAccount',
            'user',
            'sale',
            'supplierPayment',
            'consignmentPayment',
            'storeRemittance.store',
            'storeRemittance.destinationStore',
            'purchaseReturnSettlement.purchaseReturn',
            'expense.category',
            'cashDrawerMovement',
            'cashDrawerSession'
        ]);

        if ($accountId !== null) {
            $query->where('cash_account_uid', $accountId);
        } elseif ($request->filled('cash_account_uid')) {
            $query->where('cash_account_uid', $request->input('cash_account_uid'));
        }

        if ($request->filled('tipe')) {
            $query->where('tipe', $request->string('tipe'));
        }

        if ($request->filled('kategori')) {
            $query->where('kategori', $request->string('kategori'));
        }

        if ($request->filled('from') || $request->filled('start_date')) {
            $from = $request->string('from') ?: $request->string('start_date');
            // Range timestamp (bukan whereDate) supaya index (store_uid, created_at) bisa dipakai.
            $query->where('created_at', '>=', $from . ' 00:00:00');
        }

        if ($request->filled('to') || $request->filled('end_date')) {
            $to = $request->string('to') ?: $request->string('end_date');
            $query->where('created_at', '<=', $to . ' 23:59:59');
        }

        if ($request->filled('search')) {
            $search = $request->string('search');
            $isSqlite = DB::connection()->getDriverName() === 'sqlite';
            $likeOperator = $isSqlite ? 'like' : 'ilike';

            $query->where(function ($q) use ($search, $likeOperator) {
                $q->where('kategori', $likeOperator, "%{$search}%")
                  ->orWhereHas('sale', function ($sq) use ($search, $likeOperator) {
                      $sq->where('nomor_transaksi', $likeOperator, "%{$search}%");
                  })
                  ->orWhereHas('supplierPayment', function ($sq) use ($search, $likeOperator) {
                      $sq->where('nomor_pembayaran', $likeOperator, "%{$search}%")
                        ->orWhere('catatan', $likeOperator, "%{$search}%");
                  })
                  ->orWhereHas('purchaseReturnSettlement', function ($sq) use ($search, $likeOperator) {
                      $sq->where('nomor_transaksi', $likeOperator, "%{$search}%");
                  })
                  ->orWhereHas('expense', function ($sq) use ($search, $likeOperator) {
                      $sq->where('nomor_pengeluaran', $likeOperator, "%{$search}%")
                        ->orWhere('nama', $likeOperator, "%{$search}%")
                        ->orWhere('catatan', $likeOperator, "%{$search}%");
                  })
                  ->orWhereHas('storeRemittance', function ($sq) use ($search, $likeOperator) {
                      $sq->where('nomor_remittance', $likeOperator, "%{$search}%")
                        ->orWhere('catatan', $likeOperator, "%{$search}%");
                  })
                  ->orWhereHas('cashDrawerMovement', function ($sq) use ($search, $likeOperator) {
                      $sq->where('note', $likeOperator, "%{$search}%");
                  });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'amount', 'tipe', 'kategori'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        // Tiebreaker uid: stabilkan urutan antar halaman saat banyak row
        // ber-created_at identik (mis. transfer mencatat 2 ledger sekaligus),
        // supaya tidak ada item duplikat/terlewat saat pindah halaman.
        $query->orderBy('uid');

        return $query;
    }
}
