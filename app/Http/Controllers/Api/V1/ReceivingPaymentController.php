<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReceivingPaymentRequest;
use App\Models\SupplierPayment;
use App\Models\PurchaseReturnSettlement;
use App\Models\StockReceiving;
use App\Models\PurchaseReturn;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReceivingPaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SupplierPayment::query()
            ->where('status', '!=', 'void');

        if ($request->filled('stock_receiving_id')) {
            $query->where('stock_receiving_id', $request->integer('stock_receiving_id'));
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
        $stockReceivingId = $validated['receiving_id'] ?? $validated['stock_receiving_id'];
        $nominal = $validated['jumlah_bayar'] ?? $validated['nominal'];

        $receiving = StockReceiving::find($stockReceivingId);
        if (!$receiving) {
            return response()->json(['message' => 'Penerimaan barang tidak ditemukan.'], 404);
        }

        if ($receiving->status !== 'completed') {
            return response()->json(['message' => 'Tidak dapat melakukan pembayaran pada penerimaan barang yang belum selesai.'], 422);
        }

        $sisaHutang = $receiving->sisa_hutang;

        if ($nominal > $sisaHutang) {
            return response()->json([
                'message' => "Jumlah pembayaran (Rp {$nominal}) melebihi sisa hutang (Rp {$sisaHutang})."
            ], 422);
        }

        $payment = DB::transaction(function () use ($stockReceivingId, $nominal, $validated, $request) {
            $nomorTransaksi = $this->generateNomorTransaksi();

            $payment = SupplierPayment::create([
                'store_id' => $request->user()->store_id,
                'user_id' => $request->user()->id,
                'nomor_pembayaran' => $nomorTransaksi,
                'stock_receiving_id' => $stockReceivingId,
                'jumlah_bayar' => $nominal,
                'metode_pembayaran' => $validated['metode_pembayaran'],
                'cash_account_id' => $validated['cash_account_id'],
                'tanggal_bayar' => $validated['tanggal_bayar'],
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'completed',
            ]);

            return $payment;
        });

        ActivityLog::log(
            'create_supplier_payment',
            "Payment of Rp {$payment->jumlah_bayar} for invoice '{$receiving->nomor_faktur}' was recorded.",
            $payment,
            ['new' => $payment->toArray()]
        );

        return $this->responseSuccess($payment, 'Pembayaran berhasil dicatat.', 201);
    }

    public function show(int $id): JsonResponse
    {
        $payment = SupplierPayment::find($id);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($payment, 'Detail pembayaran.');
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $payment = SupplierPayment::find($id);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        if ($payment->status === 'void') {
            return response()->json(['message' => 'Pembayaran yang sudah dibatalkan tidak dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'nominal' => 'required_without:jumlah_bayar|integer|min:1',
            'jumlah_bayar' => 'required_without:nominal|integer|min:1',
            'tanggal_bayar' => 'required|date',
            'cash_account_id' => 'required|exists:cash_accounts,id',
            'metode_pembayaran' => 'required|string|max:50',
            'catatan' => 'nullable|string',
        ]);

        $nominal = $validated['jumlah_bayar'] ?? $validated['nominal'];

        $receiving = StockReceiving::find($payment->stock_receiving_id);
        if ($receiving) {
            $totalPaid = SupplierPayment::where('stock_receiving_id', $receiving->id)
                ->where('status', '!=', 'void')
                ->where('id', '!=', $payment->id)
                ->sum('jumlah_bayar');

            $totalReturns = PurchaseReturn::where('stock_receiving_id', $receiving->id)
                ->where('status', 'completed')
                ->sum('total_nominal');

            $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receiving) {
                $q->where('stock_receiving_id', $receiving->id);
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
            $payment->update([
                'jumlah_bayar' => $nominal,
                'cash_account_id' => $validated['cash_account_id'],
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

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->integer('supplier_id'));
        }

        $receivings = $query->latest()->get();

        return $this->responseSuccess($receivings, 'Outstanding Stock Receivings.');
    }

    public function paymentSummary(Request $request): JsonResponse
    {
        $id = $request->integer('receiving_id') ?: $request->integer('id');

        if (!$id) {
            return response()->json(['message' => 'Parameter receiving_id wajib diisi.'], 400);
        }

        $receiving = StockReceiving::find($id);
        if (!$receiving) {
            return response()->json(['message' => 'Data penerimaan tidak ditemukan.'], 404);
        }

        $payments = SupplierPayment::where('stock_receiving_id', $id)
            ->where('status', '!=', 'void')
            ->get();

        $totalPaid = $payments->sum('jumlah_bayar');

        $totalReturns = PurchaseReturn::where('stock_receiving_id', $id)
            ->where('status', 'completed')
            ->sum('total_nominal');

        $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($id) {
            $q->where('stock_receiving_id', $id);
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
                'id' => $payment->id,
                'jumlah' => $payment->jumlah_bayar,
                'metode' => $payment->metode_pembayaran,
                'tanggal' => $payment->tanggal_bayar ? $payment->tanggal_bayar->toDateString() : null,
            ];
        });

        return response()->json([
            'receiving_id' => $receiving->id,
            'nomor_penerimaan' => $receiving->nomor_penerimaan,
            'total_faktur' => $receiving->nilai_faktur ?? 0,
            'total_dibayar' => $totalEffectivePaid,
            'sisa_hutang' => $sisaHutang,
            'status_pembayaran' => $statusPembayaran,
            'payments' => $formattedPayments,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $payment = SupplierPayment::find($id);

        if (!$payment) {
            return response()->json(['message' => 'Data pembayaran tidak ditemukan.'], 404);
        }

        if ($payment->status === 'void') {
            return response()->json(['message' => 'Pembayaran sudah dalam status batal (void).'], 422);
        }

        $oldData = $payment->toArray();

        DB::transaction(function () use ($payment, $request) {
            $payment->update([
                'status' => 'void',
                'catatan_void' => $request->input('alasan') ?? 'Voided by user',
                'void_by' => $request->user()->id,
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

    private function generateNomorTransaksi(): string
    {
        do {
            $number = 'TX-PAY-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (SupplierPayment::where('nomor_pembayaran', $number)->exists());

        return $number;
    }
}
