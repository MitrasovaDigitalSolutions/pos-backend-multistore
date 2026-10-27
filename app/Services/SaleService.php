<?php

namespace App\Services;

use App\Domain\Sales\Contracts\SaleExtension;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\CashDrawerSession;
use App\Models\ConsignmentReceivingItem;
use App\Models\Member;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(
        protected ?SaleExtension $saleExtension = null
    ) {
        $this->saleExtension = $saleExtension;
    }

    protected function getSaleExtension(): SaleExtension
    {
        return $this->saleExtension ?? app(SaleExtension::class);
    }

    public function checkout(Request $request): JsonResponse
    {
        return $this->createSale($request);
    }

    /**
     * Create a new sale transaction (checkout).
     *
     * Moved verbatim from TransactionController::store().
     */
    public function createSale(Request $request): JsonResponse
    {
        // Idempotency check for offline sync retries
        // ponytail: bypass BelongsToStore scope — a retry may arrive under a different header store.
        if ($request->filled('uid')) {
            $existingSale = Sale::withoutGlobalScopes()->with(['items.product', 'user', 'prescriptionHistories.ingredients'])->find($request->input('uid'));
            if ($existingSale) {
                return $this->responseSuccess($existingSale, 'Transaksi sudah disinkronisasi sebelumnya.', 200);
            }
        }

        // Support both 'compounded_items' and 'prescriptions' payload formats
        if ($request->has('compounded_items') && ! $request->has('prescriptions')) {
            $prescriptions = $request->input('compounded_items');
            if (is_array($prescriptions)) {
                foreach ($prescriptions as &$racikan) {
                    if (isset($racikan['uid']) && ! isset($racikan['prescription_uid'])) {
                        $racikan['prescription_uid'] = $racikan['uid'];
                    }
                    if (isset($racikan['ingredients']) && is_array($racikan['ingredients'])) {
                        foreach ($racikan['ingredients'] as &$ing) {
                            if (isset($ing['dosis_per_kemasan']) && ! isset($ing['dosis'])) {
                                $ing['dosis'] = $ing['dosis_per_kemasan'];
                            }
                        }
                    }
                }
            }
            $request->merge(['prescriptions' => $prescriptions]);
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
            'items' => ['required_without_all:prescriptions,compounded_items', 'nullable', 'array'],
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

            // Prescriptions / Racikan (Pharmacy preset)
            'compounded_items' => ['nullable', 'array'],
            'prescriptions' => ['nullable', 'array'],
            'prescriptions.*.uid' => ['nullable', 'string'],
            'prescriptions.*.prescription_uid' => ['nullable', 'string'],
            'prescriptions.*.nama_racikan' => ['required', 'string'],
            'prescriptions.*.jenis_racikan' => ['nullable', 'string'],
            'prescriptions.*.jumlah_kemasan' => ['required', 'integer', 'min:1'],
            'prescriptions.*.aturan_pakai' => ['nullable', 'string'],
            'prescriptions.*.tuslah_fee' => ['nullable', 'numeric', 'min:0'],
            'prescriptions.*.embalase_fee' => ['nullable', 'numeric', 'min:0'],
            'prescriptions.*.total_harga' => ['nullable', 'numeric', 'min:0'],
            'prescriptions.*.notes' => ['nullable', 'string'],
            'prescriptions.*.save_as_template' => ['nullable', 'boolean'],
            'prescriptions.*.ingredients' => ['required', 'array', 'min:1'],
            'prescriptions.*.ingredients.*.product_uid' => ['required', 'string'],
            'prescriptions.*.ingredients.*.nama_produk' => ['nullable', 'string'],
            'prescriptions.*.ingredients.*.kuantitas' => ['required', 'numeric', 'min:0.0001'],
            'prescriptions.*.ingredients.*.dosis' => ['nullable', 'string'],
            'prescriptions.*.ingredients.*.dosis_per_kemasan' => ['nullable', 'string'],
            'prescriptions.*.ingredients.*.harga_satuan' => ['nullable', 'numeric', 'min:0'],
            'prescriptions.*.ingredients.*.subtotal' => ['nullable', 'numeric', 'min:0'],
            'prescriptions.*.ingredients.*.stok_tersedia' => ['nullable', 'numeric'],
        ]);

        $updatedTransaction = DB::transaction(function () use ($validated, $request) {
            $nomorTransaksi = $validated['nomor_transaksi'] ?? $this->generateTransactionNumber();
            $storeUid = (StoreContext::enabled() && StoreContext::uid())
                ? StoreContext::uid()
                : ($request->header('X-Store-UID') ?? $request->user()?->store_uid ?? $request->user()?->stores()->first()?->uid);

            $transaction = new Sale([
                'uid' => $validated['uid'] ?? (string) Str::uuid(),
                'store_uid' => $storeUid,
                'user_uid' => $request->user()->uid,
                'nomor_transaksi' => $nomorTransaksi,
                'nama_transaksi' => $validated['nama_transaksi'] ?? null,
                'status' => 'draft',
                'diskon' => $validated['diskon'] ?? 0,
                'pajak' => $validated['pajak'] ?? 0,
                'is_offline' => $validated['is_offline'] ?? false,
                'offline_id' => $validated['offline_id'] ?? null,
            ]);

            if (! empty($validated['diskon']) && (int) $validated['diskon'] > 0) {
                if (! AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_APPLY_MANUAL_DISCOUNT, false)) {
                    throw ValidationException::withMessages([
                        'diskon' => ['Pemberian diskon manual di kasir toko cabang tidak diizinkan.'],
                    ]);
                }
            }

            if (! empty($validated['created_at'])) {
                $transaction->created_at = $validated['created_at'];
            }
            if (! empty($validated['updated_at'])) {
                $transaction->updated_at = $validated['updated_at'];
            }

            $transaction->save();

            $prescriptionsPayload = $validated['prescriptions'] ?? $validated['compounded_items'] ?? null;
            if ($prescriptionsPayload) {
                $transaction->prescriptions_payload = $prescriptionsPayload;
            }

            $itemsList = $validated['items'] ?? [];
            if (empty($itemsList) && empty($prescriptionsPayload)) {
                throw ValidationException::withMessages([
                    'items' => ['Transaksi minimal harus memiliki satu produk atau obat racikan.'],
                ]);
            }

            // Add items
            $debugItems = [];

            // ponytail: prefetch semua produk (by uid / by barcode) sekali, eager load
            // pivot store supaya storeRecord() di dalam loop tidak query per item.
            $prefetch = Product::with('productStores')->where(function ($q) use ($itemsList) {
                $q->whereIn('uid', collect($itemsList)->pluck('product_uid')->filter()->all());
                $q->orWhereIn('barcode', collect($itemsList)->pluck('barcode')->filter()->all());
            })->get();
            $productsByUid = $prefetch->keyBy('uid');
            $productsByBarcode = $prefetch->where('status', '!=', 'archived')->keyBy('barcode');

            foreach ($itemsList as $itemData) {
                $product = null;
                if (! empty($itemData['product_uid'])) {
                    $product = $productsByUid->get($itemData['product_uid']);
                } elseif (! empty($itemData['barcode'])) {
                    $product = $productsByBarcode->get($itemData['barcode']);
                }

                if (! $product) {
                    throw ValidationException::withMessages([
                        'items' => ['Produk tidak ditemukan.'],
                    ]);
                }

                if ($product->status !== 'active') {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$product->nama} tidak aktif."],
                    ]);
                }

                // Raw materials are not sellable at the cashier.
                if ($product->is_raw_material) {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$product->nama} adalah bahan baku dan tidak dapat dijual."],
                    ]);
                }

                // If the frontend tries to send a price for a NON-JASA item, block it immediately!
                if (! $product->is_jasa && isset($itemData['harga_satuan'])) {
                    throw ValidationException::withMessages([
                        'items' => ["Produk {$product->nama} bukan jasa. Harga tidak dapat diubah secara manual."],
                    ]);
                }

                $storeUid = $transaction->store_uid;
                $ps = $product->storeRecord($storeUid);

                $hargaSatuan = ($product->is_jasa && isset($itemData['harga_satuan']))
                    ? (int) $itemData['harga_satuan']
                    : ($ps?->harga_jual ?? $product->harga_jual);

                $qty = (float) $itemData['quantity'];
                $subtotal = $hargaSatuan * $qty;
                $diskonItem = 0; // reset per item; jangan biarkan bocor dari item sebelumnya

                // Harga campuran grosir PER KELIPATAN: setiap kelipatan penuh min_qty_grosir
                // dihitung harga_grosir, sisa pecahannya harga normal.
                // Qty 25 dengan ambang 10 → 20 pcs grosir + 5 pcs normal.
                // Dijaga agar grosir hanya dipakai kalau benar-benar lebih murah.
                $minQtyGrosir = 0;
                $hargaGrosir = 0;
                $grosirAktif = false;
                if (! $product->is_jasa) {
                    $isGrosirEnabled = (bool) ($ps->is_grosir ?? $product->is_grosir ?? false);
                    $minQtyGrosir = (int) ($ps?->min_qty_grosir ?? $product->min_qty_grosir);
                    $hargaGrosir = (int) ($ps?->harga_grosir ?? $product->harga_grosir);
                    if ($isGrosirEnabled && $minQtyGrosir >= 2 && $qty >= $minQtyGrosir && $hargaGrosir > 0 && $hargaGrosir < $hargaSatuan) {
                        $grosirAktif = true;
                        $qtyGrosir = (int) (floor($qty / $minQtyGrosir) * $minQtyGrosir);
                        $subtotalGrosir = (int) ($hargaGrosir * $qtyGrosir + $hargaSatuan * ($qty - $qtyGrosir));
                        $diskonItem = $subtotal - $subtotalGrosir;
                    }
                }

                $isKonsinyasiInternal = (bool) ($ps?->is_konsinyasi_internal ?? false);
                $hargaPasok = $isKonsinyasiInternal ? (float) ($ps?->harga_beli ?? 0) : 0;
                $feeKomisi = $isKonsinyasiInternal ? max(0, $subtotal - ($itemData['quantity'] * $hargaPasok)) : 0;

                $transaction->items()->create([
                    'product_uid' => $product->uid,
                    'nama_produk' => $product->nama,
                    'barcode' => $product->barcode,
                    'harga_satuan' => $hargaSatuan,
                    'harga_beli' => $ps?->harga_beli ?? $product->harga_beli ?? 0,
                    'kuantitas' => $itemData['quantity'],
                    'subtotal' => $subtotal,
                    'is_taxable' => true,
                    'diskon_item' => $diskonItem ?? 0,
                    'is_konsinyasi_internal' => $isKonsinyasiInternal,
                    'harga_pasok' => $hargaPasok,
                    'fee_komisi_toko' => $feeKomisi,
                    'remittance_status' => $isKonsinyasiInternal ? 'unsettled' : 'none',
                ]);

                // Debug: rincian per barang (untuk error nominal bayar kurang)
                $debugItems[] = [
                    'produk' => $product->nama,
                    'qty' => $qty,
                    'harga_satuan' => $hargaSatuan,
                    'subtotal' => $subtotal,
                    'min_qty_grosir' => $minQtyGrosir,
                    'harga_grosir' => $hargaGrosir,
                    'grosir_aktif' => $grosirAktif,
                    'diskon_item' => $diskonItem ?? 0,
                ];
            }

            // Alokasi konsinyasi: item produk yang punya sesi konsinyasi terbuka
            // di-set consignment_receiving_item_uid + harga_beli sesi (FIFO).
            // ponytail: post-step terpisah dari loop create item — sale non-konsinyasi
            // tidak tersentuh sama sekali (guard: hanya produk bersesi terbuka yang diproses).
            $this->allocateConsignment($transaction);

            // Calculate totals
            $this->recalculateTotals($transaction, $validated['pajak'] ?? null, $validated['diskon'] ?? null);
            $transaction->refresh(); // reload calculated fields

            // Discount may not exceed the server-computed subtotal (prevents zeroing the total)
            if (($transaction->diskon + $transaction->diskon_grosir) > $transaction->subtotal) {
                throw ValidationException::withMessages([
                    'diskon' => ['Total diskon tidak boleh melebihi subtotal transaksi.'],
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
                        'debug' => [
                            'total' => $total,
                            'subtotal' => $transaction->subtotal,
                            'pajak' => $transaction->pajak,
                            'diskon' => $transaction->diskon,
                            'nominal_dibayar' => $cashReceived,
                            'items' => $debugItems,
                        ],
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
                $logMessage = "Transaction #{$transaction->uid} was paid using Cash. Received: Rp ".number_format($cashReceived, 0, ',', '.').', Change: Rp '.number_format($kembalian, 0, ',', '.');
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
                    ?? ('EDC-'.now()->timestamp);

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
                    ?? ('EDC-'.now()->timestamp);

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
                        ?? ('EDC-'.now()->timestamp);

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

            $finalTrx = $transaction->fresh(['items.product', 'user', 'member']);
            $this->getSaleExtension()->afterSaleCompleted($finalTrx, $validated);
            $finalTrx->load(['prescriptionHistories.ingredients']);
            if ($finalTrx->prescriptionHistories->isNotEmpty()) {
                try {
                    app(LedgerPostingService::class)->post($finalTrx);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            ActivityLog::log($logAction, $logMessage, $finalTrx, [
                'total' => $finalTrx->total,
                'nominal_bayar' => $finalTrx->nominal_bayar,
                'kembalian' => $finalTrx->kembalian,
            ]);

            return $finalTrx;
        });

        return $this->responseSuccess($updatedTransaction, 'Transaksi berhasil dibayar.', 201);
    }

    /**
     * Alokasi konsinyasi FIFO: item produk yang punya sesi konsinyasi terbuka
     * di-set consignment_receiving_item_uid + harga_beli = harga sesi, dan
     * qty_terjual di-increment per baris sesi (urutan created_at asc).
     * Produk eksklusif titipan — satu sesi aktif per produk; loop create item
     * asli tidak diubah agar sale non-konsinyasi identik seperti sebelumnya.
     */
    private function allocateConsignment(Sale $transaction): void
    {
        $storeUid = $transaction->store_uid;
        if (! $storeUid) {
            return;
        }

        $items = $transaction->items()->get();
        if ($items->isEmpty()) {
            return;
        }

        $productUids = $items->pluck('product_uid')->unique()->all();

        // ponytail: prefetch semua sesi konsinyasi terbuka utk produk2 ini (1 query),
        // alokasi di memori per item, hindari query per item di dalam loop.
        $openItemsByProduct = ConsignmentReceivingItem::query()
            ->whereIn('product_uid', $productUids)
            ->whereHas('receiving', function ($q) use ($storeUid) {
                $q->where('store_uid', $storeUid)->where('status', 'completed');
            })
            ->whereRaw('(kuantitas - qty_terjual - qty_diretur) > 0')
            ->orderBy('created_at')
            ->lockForUpdate()
            ->get()
            ->groupBy('product_uid');

        foreach ($items as $saleItem) {
            if ($saleItem->consignment_receiving_item_uid) {
                continue;
            }

            $product = $saleItem->product;
            if (! $product || $product->is_jasa) {
                continue;
            }

            // Sesi terbuka = receiving status completed, item masih punya sisa.
            $openItems = $openItemsByProduct->get($product->uid, collect());

            if ($openItems->isEmpty()) {
                continue;
            }

            $remaining = (float) $saleItem->kuantitas;
            $firstAllocated = null;

            foreach ($openItems as $consItem) {
                if ($remaining <= 0) {
                    break;
                }

                $sisa = (float) $consItem->kuantitas - (float) $consItem->qty_terjual - (float) $consItem->qty_diretur;
                if ($sisa <= 0) {
                    continue;
                }

                $alloc = min($remaining, $sisa);

                // Update sale item (harga_beli = harga sesi yang dialokasi)
                if ($firstAllocated === null) {
                    $saleItem->update([
                        'consignment_receiving_item_uid' => $consItem->uid,
                        'harga_beli' => (int) $consItem->harga_beli,
                    ]);
                    $firstAllocated = $consItem->uid;
                }

                $consItem->increment('qty_terjual', $alloc);
                $remaining -= $alloc;
            }
        }
    }

    private function getActiveSessionId($user): ?string
    {
        /** @var User|null $user */
        $authUser = request()->user();
        $userUid = $user ? $user->uid : ($authUser ? $authUser->uid : null);
        $session = CashDrawerSession::query()
            ->open()
            ->where('user_uid', $userUid)
            ->first();

        return $session ? $session->uid : null;
    }

    private function validateAndDeductStock(Sale $transaction, $user): void
    {
        $this->getSaleExtension()->deductStock($transaction, $user);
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

        if (! $session) {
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
            'Pembayaran tunai transaksi '.$transaction->nomor_transaksi,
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
        $diskonGrosir = 0;
        foreach ($transaction->items as $item) {
            $subtotal += $item->subtotal;
            $diskonGrosir += $item->diskon_item;
        }

        // Add compounded items / prescriptions total to subtotal
        $prescriptions = $transaction->prescriptions_payload;
        if (! $prescriptions) {
            if ($transaction->relationLoaded('prescriptionHistories') || $transaction->prescriptionHistories()->exists()) {
                $prescriptions = $transaction->prescriptionHistories;
            }
        }

        if (! empty($prescriptions)) {
            foreach ($prescriptions as $racikan) {
                $racikanTotal = 0;
                if (is_array($racikan)) {
                    $racikanTotal = (float) ($racikan['total_harga'] ?? 0);
                    if ($racikanTotal <= 0 && isset($racikan['ingredients'])) {
                        $ingSubtotal = collect($racikan['ingredients'])->sum(function ($ing) {
                            return (float) ($ing['subtotal'] ?? ((float) ($ing['harga_satuan'] ?? 0) * (float) ($ing['kuantitas'] ?? 0)));
                        });
                        $tuslah = (float) ($racikan['tuslah_fee'] ?? 0);
                        $embalase = (float) ($racikan['embalase_fee'] ?? 0);
                        $racikanTotal = $ingSubtotal + $tuslah + $embalase;
                    }
                } elseif ($racikan instanceof PrescriptionHistory) {
                    $racikanTotal = (float) $racikan->total_harga;
                }
                $subtotal += $racikanTotal;
            }
        }

        $discount = $customDiscount !== null ? $customDiscount : $transaction->diskon;
        $tax = $customTax !== null ? $customTax : $transaction->pajak;

        $transaction->update([
            'subtotal' => (int) round($subtotal),
            'diskon' => $discount,
            'diskon_grosir' => $diskonGrosir,
            'pajak' => $tax,
            'total' => (int) round(max(0, $subtotal - $discount - $diskonGrosir + $tax)),
        ]);
    }

    private function generateTransactionNumber(): string
    {
        do {
            $number = 'TRX-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
        } while (Sale::withoutGlobalScopes()->where('nomor_transaksi', $number)->exists());

        return $number;
    }

    /**
     * Return a standardized single item/mutation response.
     * Replicates App\Http\Controllers\Controller::responseSuccess() so the
     * service produces the exact same JSON structure / status codes.
     */
    private function responseSuccess($data = null, string $message = 'Operation successful.', int $code = 200): JsonResponse
    {
        return response()->json([
            'data' => $data,
            'message' => $message,
            'status' => 'success',
        ], $code);
    }
}
