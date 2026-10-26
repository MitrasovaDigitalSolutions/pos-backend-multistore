<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Sale;
use App\Services\SaleService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TransactionController extends Controller
{
    public function __construct(
        protected SaleService $saleService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Sale::query()->with(['items', 'user', 'voidBy', 'prescriptionHistories.ingredients']);

        // Kasir can only view their own transactions
        if ($user->hasRole('kasir')) {
            $query->where('user_uid', $user->uid);
        }

        // Filters
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('payment_method')) {
            $query->where('metode_pembayaran', $request->string('payment_method'));
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->date('from')->toDateString());
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->date('to')->toDateString());
        }

        // Support search (standardized) and q (fallback)
        $search = $request->input('search') ?? $request->input('q');
        if (!empty($search)) {
            $keyword = (string) $search;
            $query->where('nomor_transaksi', 'ilike', "%{$keyword}%");
            $query->orWhere('nama_transaksi', 'ilike', "%{$keyword}%");
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        
        $allowedSortColumns = ['nomor_transaksi', 'total', 'created_at', 'status'];
        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->latest();
        }

        $transactions = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($transactions);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->saleService->createSale($request);
    }

    public function show(Request $request, string $sale_uid): JsonResponse
    {
        $user = $request->user() ?? auth()->user();
        $query = Sale::with(['items', 'user', 'voidBy', 'member', 'prescriptionHistories.ingredients']);

        if ($user && $user->hasRole('kasir')) {
            $query->where('user_uid', $user->uid);
        }

        $transaction = is_numeric($sale_uid)
            ? $query->where('uid', $sale_uid)->first()
            : $query->where(function ($q) use ($sale_uid) {
                $q->where('uid', $sale_uid)
                  ->orWhere('nomor_transaksi', $sale_uid)
                  ->orWhere('offline_id', $sale_uid);
            })->first();

        if (!$transaction) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($transaction, 'Detail transaksi berhasil dimuat.');
    }

    public function void(Request $request, $id): JsonResponse
    {
        $sale = Sale::where('uid', $id)->first() ?? Sale::findOrFail($id);
        StoreContext::assertOwns($sale);

        if ($sale->status === 'void') {
            return response()->json(['message' => 'Transaksi sudah dibatalkan sebelumnya.'], 400);
        }

        $validated = $request->validate([
            'void_reason' => 'required|string',
        ]);

        DB::transaction(function () use ($sale, $validated) {
            // ponytail: void side-effects (stock restore, debt reversal, ledger cleanup,
            // cash drawer adjustment) are handled by Sale::booted() updated event.
            $sale->update([
                'status' => 'void',
                'catatan_void' => $validated['void_reason'],
                'voided_at' => now(),
                'void_by_uid' => auth()->user()->uid ?? null,
            ]);

            ActivityLog::log(
                'void_transaction',
                "Transaction #{$sale->nomor_transaksi} was voided. Reason: {$validated['void_reason']}",
                $sale
            );
        });

        return response()->json(['message' => 'Transaksi berhasil dibatalkan.']);
    }
}
