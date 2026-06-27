<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Sale;
use App\Models\SaleItem;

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

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['kode', 'nama', 'email', 'nomor_telepon', 'poin', 'status', 'created_at'];

        if (in_array($sortBy, $allowedSort, true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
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
        $validated = $request->validate([
            'kode' => 'nullable|string|max:50|unique:members,kode',
            'nama' => 'required|string|max:255',
            'email' => 'nullable|email|max:255|unique:members,email',
            'nomor_telepon' => 'nullable|string|max:50|unique:members,nomor_telepon',
            'alamat' => 'nullable|string',
            'tanggal_lahir' => 'nullable|date',
            'jenis_kelamin' => ['nullable', Rule::in(['L', 'P'])],
            'poin' => 'nullable|integer|min:0',
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $validated['kode'] = $validated['kode'] ?? $this->generateCode();
        $validated['poin'] = $validated['poin'] ?? 0;
        $validated['status'] = $validated['status'] ?? 'active';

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

        $validated = $request->validate([
            'kode' => ['nullable', 'string', 'max:50', Rule::unique('members', 'kode')->ignore($member->uid)],
            'nama' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('members', 'email')->ignore($member->uid)],
            'nomor_telepon' => ['nullable', 'string', 'max:50', Rule::unique('members', 'nomor_telepon')->ignore($member->uid)],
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
        $lastMember = Member::where('kode', 'like', 'MBR%')->orderByDesc('created_at')->first();
        $lastNumber = $lastMember ? (int) substr($lastMember->kode, 3) : 0;

        do {
            $lastNumber++;
            $code = 'MBR' . str_pad((string) $lastNumber, 6, '0', STR_PAD_LEFT);
        } while (Member::where('kode', $code)->exists());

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
            'amount' => ['required', 'integer', 'min:1'],
            'metode_pembayaran' => ['required', 'string', 'in:cash,card'],
            
            // Cash payment
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            
            // Card payment
            'jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'referensi_edc' => ['nullable', 'string', 'max:50'],
            
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        return DB::transaction(function () use ($validated, $request, $member_uid) {
            $member = Member::lockForUpdate()->find($member_uid);
            
            if (!$member) {
                return $this->responseError('Member tidak ditemukan.', 404);
            }
            
            if ($member->status !== 'active') {
                return $this->responseError('Member tidak aktif.', 422);
            }
            
            $amount = $validated['amount'];
            
            if ($amount > $member->hutang) {
                return $this->responseError(
                    'Jumlah pembayaran melebihi total hutang member.',
                    422,
                    ['amount' => ['Jumlah pembayaran tidak boleh lebih dari Rp ' . number_format($member->hutang)]]
                );
            }
            
            $metode = $validated['metode_pembayaran'];
            $paymentData = [
                'member_id' => $member->uid,
                'amount' => $amount,
                'payment_method' => $metode,
                'catatan' => $validated['catatan'] ?? null,
                'hutang_sebelum' => $member->hutang,
                'hutang_sesudah' => $member->hutang - $amount,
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
                
                $paymentData['cash_received'] = $cashReceived;
                $paymentData['kembalian'] = $cashReceived - $amount;
                
                // Record in cash drawer
                $movement = $this->recordCashDrawerDebtPayment($member, $request->user(), $amount);
                $cashDrawerSessionId = $movement?->cash_drawer_session_uid;
                $paymentData['cash_drawer_session_uid'] = $cashDrawerSessionId;

                \App\Models\CashLedger::create([
                    'cash_account_uid' => \App\Models\AppSetting::resolveCashAccountUid(\App\Models\AppSetting::CASH_ACCOUNT_REGISTER_UID),
                    'amount' => $amount,
                    'tipe' => 'inflow',
                    'kategori' => 'debt_payment',
                    'cash_drawer_session_uid' => $cashDrawerSessionId,
                    'cash_drawer_movement_uid' => $movement?->uid,
                ]);
            }
            
            // Handle card payment
            if ($metode === 'card') {
                $jenisKartu = $validated['jenis_kartu'] ?? 'debit';
                $jenisKartu = $jenisKartu === 'credit' ? 'kredit' : $jenisKartu;
                
                $paymentData['jenis_kartu'] = $jenisKartu;
                $paymentData['nomor_kartu_akhir'] = $validated['nomor_kartu_akhir'] ?? '0000';
                $paymentData['referensi_edc'] = $validated['referensi_edc'] ?? ('EDC-' . now()->timestamp);

                \App\Models\CashLedger::create([
                    'cash_account_uid' => \App\Models\AppSetting::resolveCashAccountUid(\App\Models\AppSetting::CASH_ACCOUNT_BANK_UID),
                    'amount' => $amount,
                    'tipe' => 'inflow',
                    'kategori' => 'debt_payment',
                ]);
            }
            
            // Update member hutang
            $member->decrement('hutang', $amount);

            ActivityLog::log(
                'member_debt_payment',
                "Member '{$member->nama}' paid debt of Rp " . number_format($amount),
                $member,
                $paymentData
            );
            
            $member->refresh();
            
            return $this->responseSuccess([
                'member' => $member,
                'payment' => $paymentData,
            ], 'Pembayaran hutang berhasil dicatat.');
        });
    }

    /**
     * Get member debt history
     */
    public function debtHistory(Request $request, string $member_uid): JsonResponse
    {
        $member = Member::find($member_uid);
        
        if (!$member) {
            return $this->responseError('Member tidak ditemukan.', 404);
        }
        
        // Get debt transactions (purchases on credit)
        $debtTransactions = Sale::where('member_uid', $member_uid)
            ->where('metode_pembayaran', 'debt')
            ->with(['items.product', 'user'])
            ->orderByDesc('created_at')
            ->paginate(15);
        
        // Get payment history from activity logs
        $payments = \App\Models\ActivityLog::where('action', 'member_debt_payment')
            ->where('model_type', Member::class)
            ->where('model_uid', $member_uid)
            ->orderByDesc('created_at')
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

        \App\Models\ActivityLog::log(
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
}
