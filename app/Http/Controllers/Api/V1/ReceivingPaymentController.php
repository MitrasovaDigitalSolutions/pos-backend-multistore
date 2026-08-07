<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReceivingPaymentRequest;
use App\Http\Requests\BulkPaymentRequest;
use App\Models\SupplierPayment;
use App\Models\PurchaseReturnSettlement;
use App\Models\StockReceiving;
use App\Models\PurchaseReturn;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashDrawerSession;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReceivingPaymentController extends Controller
{
    public function __construct(private readonly \App\Services\ReceivingPaymentService $receivingPaymentService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = SupplierPayment::query()
            ->with(['stockReceiving.supplier_relationship'])
            ->where('status', '!=', 'void');

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->whereHas('stockReceiving', function ($q) use ($search) {
                $q->where('nomor_penerimaan', 'ilike', "%{$search}%")
                  ->orWhere('nomor_faktur', 'ilike', "%{$search}%")
                  ->orWhere('nomor_surat_jalan', 'ilike', "%{$search}%")
                  ->orWhereHas('supplier_relationship', function ($sq) use ($search) {
                      $sq->where('nama', 'ilike', "%{$search}%");
                  });
            });
        }

        if ($request->filled('stock_receiving_uid')) {
            $query->where('stock_receiving_uid', $request->input('stock_receiving_uid'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->string('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->string('end_date'));
        }

        $payments = $query->orderBy('created_at', 'desc')->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($payments);
    }

    public function store(ReceivingPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $stockReceivingId = $validated['receiving_uid'];

        try {
            $payment = DB::transaction(function () use ($validated, $request) {
                return $this->receivingPaymentService->createPayment($validated, $request->user());
            });

            $receiving = StockReceiving::find($stockReceivingId);

            ActivityLog::log(
                'create_supplier_payment',
                "Payment of Rp {$payment->jumlah_bayar} for invoice '{$receiving->nomor_faktur}' was recorded.",
                $payment,
                ['new' => $payment->toArray()]
            );

            return $this->responseSuccess($payment, 'Pembayaran berhasil dicatat.', 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function bulkStore(BulkPaymentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        
        try {
            $payments = $this->receivingPaymentService->createBulkPayment(
                $validated['receiving_uids'],
                $request->safe()->except('receiving_uids'),
                $request->user()
            );

            // Using standard plural structure
            return $this->responseSuccess(
                $payments->map(function ($payment) {
                    return [
                        'uid' => $payment->uid,
                        'jumlah_bayar' => $payment->jumlah_bayar,
                        'receiving_uid' => $payment->stock_receiving_uid,
                        'status_pembayaran' => StockReceiving::find($payment->stock_receiving_uid)->status_pembayaran,
                    ];
                }),
                'Pembayaran massal berhasil dicatat.',
                201
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first()], 422);
        }
    }

    public function show(string $supplier_payment_uid): JsonResponse
    {
        $payment = SupplierPayment::find($supplier_payment_uid);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($payment, 'Detail pembayaran.');
    }

    public function update(Request $request, string $supplier_payment_uid): JsonResponse
    {
        $payment = SupplierPayment::find($supplier_payment_uid);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($payment);

        if ($payment->status === 'void') {
            return response()->json(['message' => 'Pembayaran yang sudah dibatalkan tidak dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'nominal' => 'required_without:jumlah_bayar|integer|min:1',
            'jumlah_bayar' => 'required_without:nominal|integer|min:1',
            'tanggal_bayar' => 'required|date',
            'cash_account_uid' => 'required|exists:cash_accounts,uid',
            'metode_pembayaran' => 'required|string|max:50',
            'catatan' => 'nullable|string',
        ]);

        $account = CashAccount::find($validated['cash_account_uid']);

        $nominal = $validated['jumlah_bayar'] ?? $validated['nominal'];

        $receiving = StockReceiving::find($payment->stock_receiving_uid);
        if ($receiving) {
            $totalPaid = SupplierPayment::where('stock_receiving_uid', $receiving->uid)
                ->where('status', '!=', 'void')
                ->where('uid', '!=', $payment->uid)
                ->sum('jumlah_bayar');

            $totalReturns = PurchaseReturn::where('stock_receiving_uid', $receiving->uid)
                ->where('status', 'completed')
                ->sum('total_nominal');

            $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receiving) {
                $q->where('stock_receiving_uid', $receiving->uid);
            })
                ->where('resolution_type', 'refund')
                ->where('status', '!=', 'void')
                ->sum('amount');

            $sisaHutang = max(0, ($receiving->nilai_faktur ?? 0) - $totalReturns - $totalPaid + $totalRefunds);

            if ($nominal > $sisaHutang) {
                return response()->json([
                    'message' => "Jumlah pembayaran (Rp {$nominal}) melebihi sisa hutang (Rp {$sisaHutang})."
                ], 422);
            }
        }

        $oldData = $payment->toArray();

        DB::transaction(function () use ($validated, $payment, $nominal) {
            $newAccountId = $validated['cash_account_uid'];
            
            if ($newAccountId !== $payment->cash_account_uid || $nominal !== $payment->jumlah_bayar) {
                $account = CashAccount::where('uid', $newAccountId)->lockForUpdate()->firstOrFail();
                $availableBalance = $account->saldo;
                
                if ($newAccountId === $payment->cash_account_uid) {
                    $availableBalance += $payment->jumlah_bayar; // Add back old amount for recalculation
                }

                if ($availableBalance < $nominal) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'cash_account_uid' => ['Saldo akun kas tidak mencukupi untuk memperbarui pembayaran ini.']
                    ]);
                }
            }

            $payment->update([
                'jumlah_bayar' => $nominal,
                'cash_account_uid' => $validated['cash_account_uid'],
                'metode_pembayaran' => $validated['metode_pembayaran'],
                'tanggal_bayar' => $validated['tanggal_bayar'],
                'catatan' => $validated['catatan'] ?? $payment->catatan,
            ]);
        });

        ActivityLog::log(
            'update_supplier_payment',
            "Payment '{$payment->nomor_pembayaran}' was updated.",
            $payment,
            ['old' => $oldData, 'new' => $payment->toArray()]
        );

        return $this->responseSuccess($payment, 'Pembayaran berhasil diperbarui.');
    }

    public function outstanding(Request $request): JsonResponse
    {
        $query = StockReceiving::query()
            ->with(['supplier_relationship'])
            ->where('status', 'completed')
            ->whereIn('status_pembayaran', ['pending', 'partially_paid', 'unpaid', 'partial']);

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        $receivings = $query->latest()->get();

        return $this->responseSuccess($receivings, 'Outstanding Stock Receivings.');
    }

    public function paymentSummary(Request $request): JsonResponse
    {
        $id = $request->input('receiving_uid') ?: $request->input('id');

        if (!$id) {
            return response()->json(['message' => 'Parameter receiving_uid wajib diisi.'], 400);
        }

        $receiving = StockReceiving::find($id);
        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        $payments = SupplierPayment::where('stock_receiving_uid', $id)
            ->where('status', '!=', 'void')
            ->get();

        $totalPaid = $payments->sum('jumlah_bayar');

        $totalReturns = PurchaseReturn::where('stock_receiving_uid', $id)
            ->where('status', 'completed')
            ->sum('total_nominal');

        $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($id) {
            $q->where('stock_receiving_uid', $id);
        })
            ->where('resolution_type', 'refund')
            ->where('status', '!=', 'void')
            ->sum('amount');

        $totalEffectivePaid = $totalPaid + $totalReturns - $totalRefunds;
        $sisaHutang = $receiving->sisa_hutang;

        $statusPembayaran = $receiving->status_pembayaran;
        if ($statusPembayaran === 'unpaid') {
            $statusPembayaran = 'pending';
        } elseif ($statusPembayaran === 'partial') {
            $statusPembayaran = 'partially_paid';
        }

        $formattedPayments = $payments->map(function ($payment) {
            return [
                'uid' => $payment->uid,
                'jumlah' => $payment->jumlah_bayar,
                'metode' => $payment->metode_pembayaran,
                'tanggal' => $payment->tanggal_bayar ? $payment->tanggal_bayar->toDateString() : null,
            ];
        });

        return response()->json([
            'receiving_uid' => $receiving->uid,
            'nomor_penerimaan' => $receiving->nomor_penerimaan,
            'total_faktur' => $receiving->nilai_faktur ?? 0,
            'total_dibayar' => $totalEffectivePaid,
            'sisa_hutang' => $sisaHutang,
            'status_pembayaran' => $statusPembayaran,
            'payments' => $formattedPayments,
        ]);
    }

    public function destroy(Request $request, string $supplier_payment_uid): JsonResponse
    {
        $payment = SupplierPayment::find($supplier_payment_uid);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($payment);

        if ($payment->status === 'void') {
            return response()->json(['message' => 'Pembayaran sudah dalam status batal (void).'], 422);
        }

        $oldData = $payment->toArray();

        DB::transaction(function () use ($payment, $request) {
            $payment->update([
                'status' => 'void',
                'catatan_void' => $request->input('alasan') ?? 'Voided by user',
                'void_by' => $request->user()->uid,
                'voided_at' => now(),
            ]);
        });

        ActivityLog::log(
            'void_supplier_payment',
            "Payment '{$payment->nomor_pembayaran}' was voided.",
            $payment,
            ['old' => $oldData, 'new' => $payment->toArray()]
        );

        return $this->responseSuccess($payment, 'Pembayaran berhasil dibatalkan (void).');
    }

    
}

