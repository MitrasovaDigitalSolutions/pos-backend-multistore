<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\AppSetting;
use App\Models\CashLedger;
use App\Models\MemberPayment;
use App\Support\StoreContext;

class MemberController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Member::query();

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode', 'ilike', "%{$search}%")
                    ->orWhere('nama', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhere('nomor_telepon', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

// Incremental sync (offline): hanya member yang diubah sejak updated_after.
        // Pakai >= supaya item dengan timestamp sama dengan watermark ikut ter-fetch
        // (bulkPut idempotent, duplikat aman). Tiebreaker uid agar pagination stabil.
        $isIncremental = $request->filled('updated_after');
        if ($isIncremental) {
            try {
                $updatedAfter = Carbon::parse($request->string('updated_after'));
                $query->where('updated_at', '>=', $updatedAfter);
            } catch (Throwable) {
                $isIncremental = false;
            }
        }

        if ($isIncremental) {
            $query->orderBy('updated_at', 'asc')->orderBy('uid', 'asc');
        } else {
            $sortBy = $request->input('sort_by', 'nama');
            $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'asc' ? 'asc' : 'desc';
            $allowedSort = ['kode', 'nama', 'email', 'nomor_telepon', 'poin', 'status', 'created_at'];

            if (in_array($sortBy, $allowedSort, true)) {
                $query->orderBy($sortBy, $sortOrder);
            } else {
                $query->orderBy('nama', 'asc');
            }
        }

        $members = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($members);
    }

    public function all(): JsonResponse
    {
        $members = Member::where('status', 'active')->orderBy('nama', 'asc')->get();

        return $this->responseSuccess($members, 'List all members fetched.');
    }

    public function store(Request $request): JsonResponse
    {
        $storeUid = StoreContext::uid();

        $validated = $request->validate([
            'kode' => 'nullable|string|max:50|unique:members,kode',
            'nama' => ['required', 'string', 'max:255', function ($attr, $value, $fail) use ($storeUid) {
                $exists = Member::withoutGlobalScopes()
                    ->whereRaw('LOWER(nama) = LOWER(?)', [$value])
                    ->where('store_uid', $storeUid)
                    ->exists();
                if ($exists) { $fail('Nama sudah digunakan di store ini.'); }
            }],
            'email' => ['nullable', 'email', 'max:255', function ($attr, $value, $fail) use ($storeUid) {
                if (empty($value)) { return; }
                $exists = Member::withoutGlobalScopes()
                    ->whereRaw('LOWER(email) = LOWER(?)', [$value])
                    ->where('store_uid', $storeUid)
                    ->exists();
                if ($exists) { $fail('Email sudah digunakan di store ini.'); }
            }],
            'nomor_telepon' => ['nullable', 'string', 'max:50', Rule::unique('members', 'nomor_telepon')->where(fn($q) => $q->where('store_uid', $storeUid))],
            'alamat' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'poin' => 'nullable|integer|min:0',
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $validated['kode'] = $validated['kode'] ?? $this->generateCode();
        $validated['poin'] = $validated['poin'] ?? 0;
        $validated['status'] = $validated['status'] ?? 'active';
        $validated['store_uid'] = $storeUid;

        $member = Member::create($validated);

        ActivityLog::log(
            'create_member',
            "Member '{$member->nama}' was created.",
            $member,
            ['new' => $member->toArray()]
        );

        return $this->responseSuccess($member, 'Member berhasil ditambahkan.', 201);
    }

    public function show(string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($member, 'Detail member fetched.');
    }

    public function update(Request $request, string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($member);

        $storeUid = $member->store_uid ?? StoreContext::uid();

        $validated = $request->validate([
            'kode' => ['nullable', 'string', 'max:50', Rule::unique('members', 'kode')->ignore($member->uid, 'uid')],
            'nama' => ['required', 'string', 'max:255', function ($attr, $value, $fail) use ($storeUid, $member) {
                $exists = Member::withoutGlobalScopes()
                    ->whereRaw('LOWER(nama) = LOWER(?)', [$value])
                    ->where('store_uid', $storeUid)
                    ->where('uid', '!=', $member->uid)
                    ->exists();
                if ($exists) { $fail('Nama sudah digunakan di store ini.'); }
            }],
            'email' => ['nullable', 'email', 'max:255', function ($attr, $value, $fail) use ($storeUid, $member) {
                if (empty($value)) { return; }
                $exists = Member::withoutGlobalScopes()
                    ->whereRaw('LOWER(email) = LOWER(?)', [$value])
                    ->where('store_uid', $storeUid)
                    ->where('uid', '!=', $member->uid)
                    ->exists();
                if ($exists) { $fail('Email sudah digunakan di store ini.'); }
            }],
            'nomor_telepon' => ['nullable', 'string', 'max:50', Rule::unique('members', 'nomor_telepon')->where(fn($q) => $q->where('store_uid', $storeUid))->ignore($member->uid, 'uid')],
            'alamat' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'poin' => 'nullable|integer|min:0',
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $oldData = array_intersect_key($member->getOriginal(), $validated);

        $member->update($validated);

        $changes = $member->getChanges();

        if (! empty($changes)) {
            ActivityLog::log(
                'update_member',
                "Member '{$member->nama}' was updated.",
                $member,
                [
                    'old' => array_intersect_key($oldData, $changes),
                    'new' => $changes,
                ]
            );
        }

        return $this->responseSuccess($member, 'Member berhasil diperbarui.');
    }

    public function destroy(string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($member);

        $memberName = $member->nama;
        $oldData = $member->toArray();

        $member->delete();

        ActivityLog::log(
            'delete_member',
            "Member '{$memberName}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Member berhasil dihapus.');
    }

    public function changeStatus(Request $request, string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($member);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);

        $oldStatus = $member->status;
        $member->update(['status' => $validated['status']]);

        ActivityLog::log(
            'change_member_status',
            "Member '{$member->nama}' status changed from {$oldStatus} to {$member->status}.",
            $member,
            ['old' => ['status' => $oldStatus], 'new' => ['status' => $member->status]]
        );

        return $this->responseSuccess($member, 'Status member berhasil diperbarui.');
    }

    public function updatePoints(Request $request, string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);

        if (! $member) {
            return response()->json(['message' => 'Member tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($member);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['add', 'subtract'])],
            'points' => 'required|integer|min:1',
            'note' => 'nullable|string|max:255',
        ]);

        $oldPoints = (int) $member->poin;
        $points = (int) $validated['points'];
        $newPoints = $validated['type'] === 'add'
            ? $oldPoints + $points
            : max(0, $oldPoints - $points);

        $member->update(['poin' => $newPoints]);

        ActivityLog::log(
            'update_member_points',
            "Member '{$member->nama}' points changed from {$oldPoints} to {$newPoints}.",
            $member,
            [
                'old' => ['poin' => $oldPoints],
                'new' => ['poin' => $newPoints],
                'type' => $validated['type'],
                'points' => $points,
                'note' => $validated['note'] ?? null,
            ]
        );

        return $this->responseSuccess($member, 'Poin member berhasil diperbarui.');
    }

    private function generateCode(): string
    {
        // ponytail: bypass BelongsToStore global scope — kode unique constraint is global,
        // so the collision check must see all stores, not just the current one.
        $lastNumber = (int) Member::withoutGlobalScopes()
            ->where('kode', 'like', 'MBR%')
            ->selectRaw("COALESCE(MAX(CAST(SUBSTRING(kode FROM 4) AS INTEGER)), 0) AS max_num")
            ->value('max_num');

        do {
            $lastNumber++;
            $code = 'MBR' . str_pad((string) $lastNumber, 6, '0', STR_PAD_LEFT);
        } while (Member::withoutGlobalScopes()->where('kode', $code)->exists());

        return $code;
    }
    /**
     * List all members with outstanding debt (hutang > 0)
     */
    public function debtList(Request $request): JsonResponse
    {
        $query = Member::where('hutang', '>', 0);

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('kode', 'ilike', "%{$search}%")
                    ->orWhere('nama', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhere('nomor_telepon', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $sortBy = $request->input('sort_by', 'hutang');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSort = ['kode', 'nama', 'hutang', 'status', 'created_at'];

        if (in_array($sortBy, $allowedSort, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('hutang', 'desc');
        }

        $members = $query->paginate($request->integer('per_page', 10));

        $summary = [
            'total_members_with_debt' => Member::where('hutang', '>', 0)->count(),
            'total_hutang' => Member::where('hutang', '>', 0)->sum('hutang'),
        ];

        return response()->json([
            'data' => $members->items(),
            'meta' => [
                'current_page' => $members->currentPage(),
                'last_page'    => $members->lastPage(),
                'per_page'     => $members->perPage(),
                'total'        => $members->total(),
            ],
            'summary' => $summary,
            'message' => 'Daftar hutang member berhasil diambil.',
            'success' => true,
        ]);
    }

    /**
     * Pay member debt
     */
    public function payDebt(Request $request, string $member_uid): JsonResponse
    {
        $validated = $request->validate([
            'uid' => ['nullable', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'metode_pembayaran' => ['required', 'string', 'in:cash,card'],
            
            // Cash payment
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            
            // Card payment
            'jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'referensi_edc' => ['nullable', 'string', 'max:50'],
            
            'catatan' => ['nullable', 'string', 'max:500'],
            'tanggal_bayar' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        // Idempotency: retry offline sync dengan uid yang sama tidak boleh double-process.
        if (! empty($validated['uid'])) {
            $existingPayment = MemberPayment::withoutGlobalScopes()->find($validated['uid']);
            if ($existingPayment) {
                $existingPayment->load('member', 'user', 'cashAccount');
                return $this->responseSuccess([
                    'member' => $existingPayment->member,
                    'payment' => $existingPayment,
                ], 'Pembayaran hutang sudah diproses sebelumnya.', 200);
            }
        }

        return DB::transaction(function () use ($validated, $request, $member_uid) {
            $member = Member::lockForUpdate()->find($member_uid);

            if (!$member) {
        return response()->json([
            'success' => false,
            'message' => 'Member tidak ditemukan.',
        ], 404);
            }

            StoreContext::assertOwns($member);

            if ($member->status !== 'active') {
        return response()->json([
            'success' => false,
            'message' => 'Member tidak aktif.',
        ], 422);
            }
            
            $amount = $validated['amount'];
            
            if ($amount > $member->hutang) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jumlah pembayaran melebihi total hutang member.',
                    'errors' => ['amount' => ['Jumlah pembayaran tidak boleh lebih dari Rp ' . number_format($member->hutang)]]
                ], 422);
            }
            
            $metode = $validated['metode_pembayaran'];
            $hutangSebelum = (int) $member->hutang;
            $hutangSesudah = $hutangSebelum - $amount;

            // Base payment attributes
            $paymentAttrs = [
                'member_uid' => $member->uid,
                'user_uid' => $request->user()->uid,
                'nomor_pembayaran' => MemberPayment::generateNomor(),
                'jumlah_bayar' => $amount,
                'metode_pembayaran' => $metode,
                'hutang_sebelum' => $hutangSebelum,
                'hutang_sesudah' => $hutangSesudah,
                'tanggal_bayar' => $request->input('tanggal_bayar', now()->toDateString()),
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'completed',
            ];
            
            // Handle cash payment
            if ($metode === 'cash') {
                $cashReceived = $validated['cash_received'] ?? null;
                
                if ($cashReceived === null) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Nominal bayar wajib diisi untuk pembayaran tunai.'],
                    ]);
                }
                
                $cashReceived = (int) $cashReceived;
                
                if ($cashReceived < $amount) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Nominal bayar kurang dari jumlah pembayaran hutang.'],
                    ]);
                }
                
                $paymentAttrs['cash_received'] = $cashReceived;
                $paymentAttrs['kembalian'] = $cashReceived - $amount;

                $cashAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                $paymentAttrs['cash_account_uid'] = $cashAccountUid;
                
                // Record in cash drawer
                $movement = $this->recordCashDrawerDebtPayment($member, $request->user(), $amount);
                $paymentAttrs['cash_drawer_session_uid'] = $movement?->cash_drawer_session_uid;
                $paymentAttrs['cash_drawer_movement_uid'] = $movement?->uid;
            }
            
            // Handle card payment
            if ($metode === 'card') {
                $jenisKartu = $validated['jenis_kartu'] ?? 'debit';
                $jenisKartu = $jenisKartu === 'credit' ? 'kredit' : $jenisKartu;
                
                $paymentAttrs['jenis_kartu'] = $jenisKartu;
                $paymentAttrs['nomor_kartu_akhir'] = $validated['nomor_kartu_akhir'] ?? '0000';
                $paymentAttrs['referensi_edc'] = $validated['referensi_edc'] ?? ('EDC-' . now()->timestamp);

                $paymentAttrs['cash_account_uid'] = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_BANK_UID);
            }

            // Create the MemberPayment record (uid dari client untuk idempotency offline)
            $paymentAttrs['uid'] = $validated['uid'] ?? null;
            $payment = MemberPayment::create($paymentAttrs);
            
            // Record cash ledger, linked to the member payment
            CashLedger::create([
                'cash_account_uid' => $paymentAttrs['cash_account_uid'],
                'amount' => $amount,
                'tipe' => 'inflow',
                'kategori' => 'debt_payment',
                'member_payment_uid' => $payment->uid,
                'cash_drawer_session_uid' => $paymentAttrs['cash_drawer_session_uid'] ?? null,
                'cash_drawer_movement_uid' => $paymentAttrs['cash_drawer_movement_uid'] ?? null,
            ]);
            
            // Update member hutang
            $member->decrement('hutang', $amount);

            ActivityLog::log(
                'member_debt_payment',
                "Member '{$member->nama}' paid debt of Rp " . number_format($amount),
                $member,
                [
                    'member_payment_uid' => $payment->uid,
                    'nomor_pembayaran' => $payment->nomor_pembayaran,
                    'amount' => $amount,
                    'metode_pembayaran' => $metode,
                    'hutang_sebelum' => $hutangSebelum,
                    'hutang_sesudah' => $hutangSesudah,
                ]
            );
            
            $member->refresh();
            $payment->load('member', 'user', 'cashAccount');
            
            return $this->responseSuccess([
                'member' => $member,
                'payment' => $payment,
            ], 'Pembayaran hutang berhasil dicatat.');
        });
    }

    /**
     * Void a member debt payment. Restores the member's hutang and reverses the
     * cash side (compensating CashLedger entry) via MemberPaymentObserver. The GL
     * AR rows are cleared automatically by LedgerPostingService's isVoided() guard.
     */
    public function voidDebtPayment(Request $request, string $member_uid, string $payment_uid): JsonResponse
    {
        $member = Member::find($member_uid);
        if (!$member) {
            return response()->json(['success' => false, 'message' => 'Member tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($member);

        $payment = MemberPayment::where('uid', $payment_uid)
            ->where('member_uid', $member_uid)
            ->first();
        if (!$payment) {
            return response()->json(['success' => false, 'message' => 'Pembayaran hutang tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($payment);

        if ($payment->status === 'void') {
            return response()->json(['success' => false, 'message' => 'Pembayaran sudah dibatalkan.'], 422);
        }

        $payment->update([
            'status' => 'void',
            'voided_at' => now(),
            'void_by_uid' => $request->user()->uid,
            'catatan_void' => $request->input('alasan') ?? 'Dibatalkan oleh user',
        ]);

        ActivityLog::log(
            'void_member_debt_payment',
            "Pembayaran hutang member '{$member->nama}' dibatalkan.",
            $member,
            ['member_payment_uid' => $payment->uid, 'nomor_pembayaran' => $payment->nomor_pembayaran]
        );

        return $this->responseSuccess($payment, 'Pembayaran hutang berhasil dibatalkan.');
    }

    /**
     * Get member debt history
     */
    public function debtHistory(Request $request, string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);
        
        if (!$member) {
        return response()->json([
            'success' => false,
            'message' => 'Member tidak ditemukan.',
        ], 404);
        }
        
        // Get debt transactions (purchases on credit)
        $debtTransactions = Sale::where('member_uid', $member_uid)
            ->where('metode_pembayaran', 'debt')
            ->with(['items.product', 'user'])
            ->orderByDesc('created_at')
            ->paginate(15);
        
        // Get payment history from member_payments table
        $payments = MemberPayment::where('member_uid', $member_uid)
            ->with(['user', 'cashAccount'])
            ->orderByDesc('tanggal_bayar')
            ->paginate(15);
        
        return $this->responseSuccess([
            'member' => $member,
            'debt_transactions' => $debtTransactions,
            'payments' => $payments,
        ]);
    }

    private function recordCashDrawerDebtPayment(Member $member, $user, int $amount): ?CashDrawerMovement
    {
        $session = CashDrawerSession::query()
            ->open()
            ->where('user_uid', $user->uid)
            ->lockForUpdate()
            ->first();

        if (!$session) {
            return null;
        }

        $balanceBefore = $session->expected_cash;
        $balanceAfter = $balanceBefore + $amount;

        $session->update([
            'expected_cash' => $balanceAfter,
            'cash_sales_total' => $session->cash_sales_total + $amount,
        ]);

        $movement = $session->recordMovement(
            'debt_payment',
            $amount,
            $balanceBefore,
            $balanceAfter,
            $user,
            "Pembayaran hutang member {$member->nama}",
            $member->uid,
            'member'
        );

        ActivityLog::log(
            'cash_drawer_debt_payment',
            "Cash drawer #{$session->uid} recorded debt payment from member {$member->nama}.",
            $session,
            [
                'movement_uid' => $movement->uid,
                'member_uid' => $member->uid,
                'member_name' => $member->nama,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
            ]
        );

        return $movement;
    }

    public function paymentsList(Request $request): JsonResponse
    {
        $query = MemberPayment::with(['member', 'cashAccount', 'user']);

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->whereHas('member', function ($q) use ($search) {
                $q->where('kode', 'ilike', "%{$search}%")
                    ->orWhere('nama', 'ilike', "%{$search}%");
            });
        }

        $payments = $query->latest('tanggal_bayar')
            ->orderBy('created_at', 'desc')
            ->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($payments);
    }
}

