<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashDrawerMovement;
use App\Models\CashDrawerSession;
use App\Models\Member;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Sale::query()->with(['items.product', 'user', 'voidBy']);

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
        // Idempotency check for offline sync retries
        if ($request->filled('uid')) {
            $existingSale = Sale::with(['items.product', 'user'])->find($request->input('uid'));
            if ($existingSale) {
                return $this->responseSuccess($existingSale, 'Transaksi sudah disinkronisasi sebelumnya.', 200);
            }
        }

        $validated = $request->validate([
            'uid' => ['nullable', 'uuid'],
            'updated_at' => ['nullable', 'date'],
            'nomor_transaksi' => ['nullable', 'string', 'max:30', 'unique:sales,nomor_transaksi'],
            'nama_transaksi' => ['nullable', 'string', 'max:100'],
            'is_offline' => ['nullable', 'boolean'],
            'offline_id' => ['nullable', 'uuid'],
            'created_at' => ['nullable', 'date'],
            'diskon' => ['nullable', 'integer', 'min:0'],
            'pajak' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required_without:items.*.barcode', 'nullable', 'string', 'exists:products,uid'],
            'items.*.barcode' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'numeric', 'min:1'],
            'items.*.harga_satuan' => ['nullable', 'numeric', 'min:0'],
            
            // Payment fields
            'metode_pembayaran' => ['required', 'string', 'in:cash,card,split,debt'],
            
            // Debt payment validation
            'member_uid' => ['nullable', 'string', 'exists:members,uid'],
            'debt_details' => ['nullable', 'array'],
            'debt_details.cash_received' => ['nullable', 'numeric', 'min:0'],
            'debt_details.debt_amount' => ['nullable', 'numeric', 'min:0'],
            'debt_details.cash_amount' => ['nullable', 'numeric', 'min:0'],
            'debt_details.card_amount' => ['nullable', 'numeric', 'min:0'],
            'debt_details.jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'debt_details.card_type' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'debt_details.nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'debt_details.last_four' => ['nullable', 'string', 'size:4'],
            'debt_details.referensi_edc' => ['nullable', 'string', 'max:50'],
            'debt_details.reference_number' => ['nullable', 'string', 'max:50'],
            
            // Cash payment validation
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'nominal_bayar' => ['nullable', 'numeric', 'min:0'],
            'cash_details' => ['nullable', 'array'],
            'cash_details.cash_received' => ['nullable', 'numeric', 'min:0'],
            'cash_details.nominal_bayar' => ['nullable', 'numeric', 'min:0'],
            
            // Card payment validation
            'jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'card_type' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'last_four' => ['nullable', 'string', 'size:4'],
            'referensi_edc' => ['nullable', 'string', 'max:50'],
            'reference_number' => ['nullable', 'string', 'max:50'],
            'card_details' => ['nullable', 'array'],
            'card_details.jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'card_details.card_type' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'card_details.nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'card_details.last_four' => ['nullable', 'string', 'size:4'],
            'card_details.referensi_edc' => ['nullable', 'string', 'max:50'],
            'card_details.reference_number' => ['nullable', 'string', 'max:50'],
            
            // Split payment validation
            'cash_amount' => ['nullable', 'integer', 'min:0'],
            'card_amount' => ['nullable', 'integer', 'min:0'],
            'split_details' => ['nullable', 'array'],
            'split_details.cash_amount' => ['nullable', 'integer', 'min:0'],
            'split_details.card_amount' => ['nullable', 'integer', 'min:0'],
            'split_details.cash_received' => ['nullable', 'numeric', 'min:0'],
            'split_details.nominal_bayar' => ['nullable', 'numeric', 'min:0'],
            'split_details.jenis_kartu' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'split_details.card_type' => ['nullable', 'string', 'in:debit,kredit,credit'],
            'split_details.nomor_kartu_akhir' => ['nullable', 'string', 'size:4'],
            'split_details.last_four' => ['nullable', 'string', 'size:4'],
            'split_details.referensi_edc' => ['nullable', 'string', 'max:50'],
            'split_details.reference_number' => ['nullable', 'string', 'max:50'],
        ]);

        $updatedTransaction = DB::transaction(function () use ($validated, $request) {
            $nomorTransaksi = $validated['nomor_transaksi'] ?? $this->generateTransactionNumber();
            
            $transaction = new Sale([
                'uid' => $validated['uid'] ?? (string) Str::uuid(),
                'store_uid' => $request->user()->store_uid,
                'user_uid' => $request->user()->uid,
                'nomor_transaksi' => $nomorTransaksi,
                'nama_transaksi' => $validated['nama_transaksi'] ?? null,
                'status' => 'draft',
                'diskon' => $validated['diskon'] ?? 0,
                'pajak' => $validated['pajak'] ?? 0,
                'is_offline' => $validated['is_offline'] ?? false,
                'offline_id' => $validated['offline_id'] ?? null,
            ]);

            if (!empty($validated['created_at'])) {
                $transaction->created_at = $validated['created_at'];
            }
            if (!empty($validated['updated_at'])) {
                $transaction->updated_at = $validated['updated_at'];
            }

            $transaction->save();

            // Add items
            foreach ($validated['items'] as $itemData) {
                $product = null;
                if (!empty($itemData['product_uid'])) {
                    $product = Product::find($itemData['product_uid']);
                } elseif (!empty($itemData['barcode'])) {
                    $product = Product::where('barcode', $itemData['barcode'])
                        ->where('status', '!=', 'archived')
                        ->first();
                }

                if (!$product) {
                    throw ValidationException::withMessages([
                        'items' => ['Produk tidak ditemukan.'],
                    ]);
                }

                if ($product->status !== 'active') {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$product->nama} tidak aktif."],
                    ]);
                }

                // If the frontend tries to send a price for a NON-JASA item, block it immediately!
                if (!$product->is_jasa && isset($itemData['harga_satuan'])) {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$product->nama} bukan jasa. Harga tidak dapat diubah secara manual."],
                    ]);
                }

                $hargaSatuan = ($product->is_jasa && isset($itemData['harga_satuan'])) 
                    ? (int) $itemData['harga_satuan'] 
                    : $product->harga;

                $subtotal = $hargaSatuan * $itemData['quantity'];

                $transaction->items()->create([
                    'product_uid' => $product->uid,
                    'nama_produk' => $product->nama,
                    'barcode' => $product->barcode,
                    'harga_satuan' => $hargaSatuan,
                    'harga_beli' => $product->harga_beli ?? 0,
                    'kuantitas' => $itemData['quantity'],
                    'subtotal' => $subtotal,
                    'is_taxable' => true,
                    'diskon_item' => 0,
                ]);
            }

            // Calculate totals
            $this->recalculateTotals($transaction, $validated['pajak'] ?? null, $validated['diskon'] ?? null);
            $transaction->refresh(); // reload calculated fields

            // Discount may not exceed the server-computed subtotal (prevents zeroing the total)
            if ($transaction->diskon > $transaction->subtotal) {
                throw ValidationException::withMessages([
                    'diskon' => ['Diskon tidak boleh melebihi subtotal transaksi.'],
                ]);
            }

            $total = $transaction->total;
            $metode = $validated['metode_pembayaran'];
            $activeSessionId = $this->getActiveSessionId($request->user());

            $paymentDetails = [];

            if ($metode === 'cash') {
                $memberId = $validated['member_uid'] ?? null;
                $cashReceived = $validated['cash_received'] 
                    ?? $validated['nominal_bayar'] 
                    ?? data_get($validated, 'cash_details.cash_received')
                    ?? data_get($validated, 'cash_details.nominal_bayar')
                    ?? null;

                if ($cashReceived === null) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Nominal bayar wajib diisi.'],
                    ]);
                }
                $cashReceived = (int) preg_replace('/[^0-9]/', '', (string) $cashReceived);
                if ($cashReceived < $total) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Nominal bayar kurang dari total transaksi.'],
                    ]);
                }

                $this->validateAndDeductStock($transaction, $request->user());
                $cashDrawerSessionId = $this->recordCashDrawerSale($transaction, $request->user(), $total);

                $kembalian = $cashReceived - $total;
                $paymentDetails = [
                    'status' => 'completed',
                    'metode_pembayaran' => 'cash',
                    'nominal_bayar' => $cashReceived,
                    'kembalian' => $kembalian,
                    'cash_amount' => $total,
                    'card_amount' => 0,
                    'cash_drawer_session_uid' => $cashDrawerSessionId ?? $activeSessionId,
                    'member_uid' => $memberId,
                ];
                
                $logAction = 'checkout_cash';
                $logMessage = "Transaction #{$transaction->uid} was paid using Cash. Received: Rp " . number_format($cashReceived, 0, ',', '.') . ", Change: Rp " . number_format($kembalian, 0, ',', '.');
            } elseif ($metode === 'card') {
                $memberId = $validated['member_uid'] ?? null;

                $jenisKartu = $validated['jenis_kartu'] 
                    ?? $validated['card_type'] 
                    ?? data_get($validated, 'card_details.jenis_kartu')
                    ?? data_get($validated, 'card_details.card_type')
                    ?? 'debit';

                $nomorKartuAkhir = $validated['nomor_kartu_akhir'] 
                    ?? $validated['last_four'] 
                    ?? data_get($validated, 'card_details.nomor_kartu_akhir')
                    ?? data_get($validated, 'card_details.last_four')
                    ?? '0000';

                $referensiEdc = $validated['referensi_edc'] 
                    ?? $validated['reference_number'] 
                    ?? data_get($validated, 'card_details.referensi_edc')
                    ?? data_get($validated, 'card_details.reference_number')
                    ?? ('EDC-' . now()->timestamp);

                $jenisKartu = $jenisKartu === 'credit' ? 'kredit' : $jenisKartu;

                $this->validateAndDeductStock($transaction, $request->user());

                $paymentDetails = [
                    'status' => 'completed',
                    'metode_pembayaran' => 'card',
                    'nominal_bayar' => $total,
                    'kembalian' => 0,
                    'cash_amount' => 0,
                    'card_amount' => $total,
                    'jenis_kartu' => $jenisKartu,
                    'nomor_kartu_akhir' => $nomorKartuAkhir,
                    'referensi_edc' => $referensiEdc,
                    'member_uid' => $memberId,
                    'cash_drawer_session_uid' => $activeSessionId,
                ];

                $logAction = 'checkout_card';
                $logMessage = "Transaction #{$transaction->uid} was paid using Card.";
            } elseif ($metode === 'split') {
                $memberId = $validated['member_uid'] ?? null;
                $cashAmount = $validated['cash_amount'] 
                    ?? data_get($validated, 'split_details.cash_amount') 
                    ?? null;

                $cardAmount = $validated['card_amount'] 
                    ?? data_get($validated, 'split_details.card_amount') 
                    ?? null;

                if ($cashAmount === null || $cardAmount === null) {
                    throw ValidationException::withMessages([
                        'cash_amount' => ['Split payment requires both cash_amount and card_amount.'],
                    ]);
                }

                if (($cashAmount + $cardAmount) < $total) {
                    throw ValidationException::withMessages([
                        'cash_amount' => ['Jumlah kombinasi split kurang dari total transaksi.'],
                    ]);
                }

                $nominalBayar = $validated['nominal_bayar'] 
                    ?? $validated['cash_received'] 
                    ?? data_get($validated, 'cash_details.cash_received')
                    ?? data_get($validated, 'cash_details.nominal_bayar')
                    ?? data_get($validated, 'split_details.cash_received')
                    ?? data_get($validated, 'split_details.nominal_bayar')
                    ?? null;

                if ($nominalBayar === null) {
                    throw ValidationException::withMessages([
                        'nominal_bayar' => ['Nominal bayar tunai wajib diisi.'],
                    ]);
                }

                if ($nominalBayar < $cashAmount) {
                    throw ValidationException::withMessages([
                        'nominal_bayar' => ['Nominal bayar tunai kurang dari porsi split tunai.'],
                    ]);
                }

                $jenisKartu = $validated['jenis_kartu'] 
                    ?? $validated['card_type'] 
                    ?? data_get($validated, 'card_details.jenis_kartu')
                    ?? data_get($validated, 'card_details.card_type')
                    ?? data_get($validated, 'split_details.jenis_kartu')
                    ?? data_get($validated, 'split_details.card_type')
                    ?? 'debit';

                $nomorKartuAkhir = $validated['nomor_kartu_akhir'] 
                    ?? $validated['last_four'] 
                    ?? data_get($validated, 'card_details.nomor_kartu_akhir')
                    ?? data_get($validated, 'card_details.last_four')
                    ?? data_get($validated, 'split_details.nomor_kartu_akhir')
                    ?? data_get($validated, 'split_details.last_four')
                    ?? '0000';

                $referensiEdc = $validated['referensi_edc'] 
                    ?? $validated['reference_number'] 
                    ?? data_get($validated, 'card_details.referensi_edc')
                    ?? data_get($validated, 'card_details.reference_number')
                    ?? data_get($validated, 'split_details.referensi_edc')
                    ?? data_get($validated, 'split_details.reference_number')
                    ?? ('EDC-' . now()->timestamp);

                $jenisKartu = $jenisKartu === 'credit' ? 'kredit' : $jenisKartu;

                $this->validateAndDeductStock($transaction, $request->user());
                $cashDrawerSessionId = $this->recordCashDrawerSale($transaction, $request->user(), (int) $cashAmount);

                $paymentDetails = [
                    'status' => 'completed',
                    'metode_pembayaran' => 'split',
                    'nominal_bayar' => $nominalBayar + $cardAmount,
                    'kembalian' => $nominalBayar - $cashAmount,
                    'cash_amount' => $cashAmount,
                    'card_amount' => $cardAmount,
                    'jenis_kartu' => $jenisKartu,
                    'nomor_kartu_akhir' => $nomorKartuAkhir,
                    'referensi_edc' => $referensiEdc,
                    'cash_drawer_session_uid' => $cashDrawerSessionId ?? $activeSessionId,
                    'member_uid' => $memberId,
                ];

                $logAction = 'checkout_split';
                $logMessage = "Transaction #{$transaction->uid} was paid using Split payment.";
            } elseif ($metode === 'debt') {
                $memberId = $validated['member_uid'] ?? null;

                if (! $memberId) {
                    throw ValidationException::withMessages([
                        'member_uid' => ['Member ID wajib diisi untuk pembayaran hutang.'],
                    ]);
                }

                $member = Member::find($memberId);
                if (! $member) {
                    throw ValidationException::withMessages([
                        'member_uid' => ['Member tidak ditemukan.'],
                    ]);
                }

                if ($member->status !== 'active') {
                    throw ValidationException::withMessages([
                        'member_uid' => ['Member tidak aktif.'],
                    ]);
                }

                // 1. Ambil porsi cash DP (cash_amount) dengan fallback ke cash_received (backward-compat)
                $cashAmount = (int) preg_replace('/[^0-9]/', '', (string) (
                    $validated['cash_amount']
                    ?? data_get($validated, 'debt_details.cash_amount')
                    ?? $validated['cash_received']
                    ?? data_get($validated, 'debt_details.cash_received')
                    ?? 0
                ));

                // 2. Ambil porsi transfer DP (card_amount)
                $cardAmount = (int) preg_replace('/[^0-9]/', '', (string) (
                    $validated['card_amount']
                    ?? data_get($validated, 'debt_details.card_amount')
                    ?? 0
                ));

                $totalDp = $cashAmount + $cardAmount;

                if ($totalDp < 0 || $totalDp > $total) {
                    throw ValidationException::withMessages([
                        'cash_received' => ['Nominal Down Payment (DP) tidak valid.'],
                    ]);
                }

                // Hitung kembalian DP Tunai jika user menginput nominal_bayar / cash_received fisik yang lebih besar
                $physicalCashReceived = (int) preg_replace('/[^0-9]/', '', (string) (
                    $validated['cash_received']
                    ?? data_get($validated, 'debt_details.cash_received')
                    ?? $cashAmount
                ));
                $kembalian = 0;
                if ($physicalCashReceived > $cashAmount) {
                    $kembalian = $physicalCashReceived - $cashAmount;
                }

                $this->validateAndDeductStock($transaction, $request->user());
                
                // Catat di cash drawer hanya untuk DP cash
                $cashDrawerSessionId = null;
                if ($cashAmount > 0) {
                    $cashDrawerSessionId = $this->recordCashDrawerSale($transaction, $request->user(), $cashAmount);
                }

                $debtAmount = $total - $totalDp;
                if ($debtAmount > 0) {
                    $member->increment('hutang', $debtAmount);
                }

                // Ambil detail kartu jika ada DP transfer
                $jenisKartu = null;
                $nomorKartuAkhir = null;
                $referensiEdc = null;

                if ($cardAmount > 0) {
                    $jenisKartu = $validated['jenis_kartu'] 
                        ?? $validated['card_type'] 
                        ?? data_get($validated, 'card_details.jenis_kartu')
                        ?? data_get($validated, 'card_details.card_type')
                        ?? data_get($validated, 'debt_details.jenis_kartu')
                        ?? data_get($validated, 'debt_details.card_type')
                        ?? 'debit';

                    $nomorKartuAkhir = $validated['nomor_kartu_akhir'] 
                        ?? $validated['last_four'] 
                        ?? data_get($validated, 'card_details.nomor_kartu_akhir')
                        ?? data_get($validated, 'card_details.last_four')
                        ?? data_get($validated, 'debt_details.nomor_kartu_akhir')
                        ?? data_get($validated, 'debt_details.last_four')
                        ?? '0000';

                    $referensiEdc = $validated['referensi_edc'] 
                        ?? $validated['reference_number'] 
                        ?? data_get($validated, 'card_details.referensi_edc')
                        ?? data_get($validated, 'card_details.reference_number')
                        ?? data_get($validated, 'debt_details.referensi_edc')
                        ?? data_get($validated, 'debt_details.reference_number')
                        ?? ('EDC-' . now()->timestamp);

                    $jenisKartu = $jenisKartu === 'credit' ? 'kredit' : $jenisKartu;
                }

                $paymentDetails = [
                    'status' => 'completed',
                    'metode_pembayaran' => 'debt',
                    'member_uid' => $memberId,
                    'nominal_bayar' => $total, // Nominal total transaksi
                    'kembalian' => $kembalian,
                    'cash_amount' => $cashAmount,
                    'card_amount' => $cardAmount,
                    'debt_amount' => $debtAmount,
                    'cash_drawer_session_uid' => $cashDrawerSessionId ?? $activeSessionId,
                    'jenis_kartu' => $jenisKartu,
                    'nomor_kartu_akhir' => $nomorKartuAkhir,
                    'referensi_edc' => $referensiEdc,
                ];

                $logAction = 'checkout_debt';
                $logMessage = "Transaction #{$transaction->uid} paid by member {$member->nama}: cash DP Rp {$cashAmount}, card DP Rp {$cardAmount}, debt Rp {$debtAmount}.";
            }

            $transaction->update($paymentDetails);

            $finalTrx = $transaction->fresh(['items.product', 'user','member']);
            ActivityLog::log($logAction, $logMessage, $finalTrx, [
                'total' => $finalTrx->total,
                'nominal_bayar' => $finalTrx->nominal_bayar,
                'kembalian' => $finalTrx->kembalian,
            ]);

            return $finalTrx;
        });

        return $this->responseSuccess($updatedTransaction, 'Transaksi berhasil dibayar.', 201);
    }

    public function show(Request $request, string $sale_uid): JsonResponse
    {
        $user = $request->user() ?? auth()->guard('api')->user();
        $query = Sale::with(['items.product', 'user', 'voidBy', 'member']);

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

    private function getActiveSessionId($user): ?string
    {
        /** @var \App\Models\User|null $user */
        /** @var \App\Models\User|null $authUser */
        $authUser = auth()->guard('api')->user();
        $userUid = $user ? $user->uid : ($authUser ? $authUser->uid : null);
        $session = CashDrawerSession::query()
            ->open()
            ->where('user_uid', $userUid)
            ->first();

        return $session ? $session->uid : null;
    }

    private function validateAndDeductStock(Sale $transaction, $user): void
    {
        if ($transaction->items()->count() === 0) {
            throw ValidationException::withMessages([
                'items' => ['Transaksi tidak memiliki item.'],
            ]);
        }

        foreach ($transaction->items as $item) {
            $product = Product::where('uid', $item->product_uid)->lockForUpdate()->first();
            
            if (!$product) {
                throw ValidationException::withMessages([
                    'items' => ["Produk {$item->nama_produk} tidak ditemukan."],
                ]);
            }

            // Skip stock checking, decrementing, and logging for services
            if ($product->is_jasa) {
                continue;
            }

            if ($product->stok < $item->kuantitas) {
                throw ValidationException::withMessages([
                    'items' => ["Stok {$product->nama} tidak mencukupi. Sisa stok: {$product->stok}."],
                ]);
            }

            $stokSebelum = $product->stok;
            $stokSesudah = $stokSebelum - $item->kuantitas;

            $product->decrement('stok', $item->kuantitas);

            StockMovement::create([
                'store_uid' => $user->store_uid,
                'product_uid' => $product->uid,
                'tipe' => 'sale',
                'kuantitas' => -$item->kuantitas,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'referensi_uid' => $transaction->uid,
                'referensi_tipe' => 'sale',
                'alasan' => 'Transaksi penjualan ' . $transaction->nomor_transaksi,
                'user_uid' => $user->uid,
            ]);
        }
    }

    private function recordCashDrawerSale(Sale $transaction, $user, int $cashAmount): ?string
    {
        if ($cashAmount <= 0) {
            return null;
        }

        $session = CashDrawerSession::query()
            ->open()
            ->where('user_uid', $user->uid)
            ->lockForUpdate()
            ->first();

        if (!$session) {
            return null;
        }

        $balanceBefore = $session->expected_cash;
        $balanceAfter = $balanceBefore + $cashAmount;

        $session->update([
            'expected_cash' => $balanceAfter,
            'cash_sales_total' => $session->cash_sales_total + $cashAmount,
        ]);

        $movement = $session->recordMovement(
            'cash_sale',
            $cashAmount,
            $balanceBefore,
            $balanceAfter,
            $user,
            'Pembayaran tunai transaksi ' . $transaction->nomor_transaksi,
            $transaction->uid,
            'sale'
        );

        ActivityLog::log(
            'cash_drawer_cash_sale',
            "Cash drawer #{$session->uid} recorded cash sale for transaction {$transaction->nomor_transaksi}.",
            $session,
            [
                'movement_uid' => $movement->uid,
                'transaction_uid' => $transaction->uid,
                'transaction_number' => $transaction->nomor_transaksi,
                'amount' => $cashAmount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
            ]
        );

        return $session->uid;
    }



    private function recalculateTotals(Sale $transaction, ?int $customTax = null, ?int $customDiscount = null): void
    {
        $subtotal = 0;
        foreach ($transaction->items as $item) {
            $subtotal += $item->subtotal;
        }

        $discount = $customDiscount !== null ? $customDiscount : $transaction->diskon;
        $tax = $customTax !== null ? $customTax : $transaction->pajak;

        $transaction->update([
            'subtotal' => $subtotal,
            'diskon' => $discount,
            'pajak' => $tax,
            'total' => max(0, $subtotal - $discount + $tax),
        ]);
    }

    private function generateTransactionNumber(): string
    {
        do {
            $number = 'TRX-' . now()->format('Ymd') . '-' . strtoupper(Str::random(5));
        } while (Sale::where('nomor_transaksi', $number)->exists());

        return $number;
    }

    public function void(Request $request, $id): JsonResponse
    {
        $sale = Sale::where('uid', $id)->first() ?? Sale::findOrFail($id);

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
                'void_by_uid' => auth()->guard('api')->user()->uid ?? null,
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
