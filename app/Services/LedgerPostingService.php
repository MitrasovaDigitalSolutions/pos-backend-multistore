<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetPenyusutan;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\ChartOfAccount;
use App\Models\ConsignmentPayment;
use App\Models\Expense;
use App\Models\GeneralLedger;
use App\Models\MemberPayment;
use App\Models\Production;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\StockReceiving;
use App\Models\StockTransfer;
use App\Models\StoreRemittance;
use App\Models\SupplierPayment;
use App\Models\TransactionCoaMapping;
use App\Support\StoreContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LedgerPostingService
{
    private array $coaCache = [];
    private array $mappingCache = [];
    private array $transferNoCache = [];

    // ponytail: observer is a shared singleton, so caches persist across requests.
    // Invalidate after a mapping change (or in tests) so new transactions use fresh data.
    public function clearCaches(): void
    {
        $this->coaCache = [];
        $this->mappingCache = [];
        $this->transferNoCache = [];
    }

    private function coaUid(string $kode): string
    {
        if (!isset($this->coaCache[$kode])) {
            $coa = ChartOfAccount::where('kode', $kode)->firstOrFail();
            $this->coaCache[$kode] = $coa->uid;
        }

        return $this->coaCache[$kode];
    }

    // ponytail: returns a CoA kode, not a uid; addLine() converts kode->uid once
    private function cashCoaUid(?string $cashAccountUid): string
    {
        if ($cashAccountUid) {
            $ca = CashAccount::find($cashAccountUid);
            if ($ca && $ca->tipe === 'bank') {
                return '1-1200';
            }
        }

        return '1-1100';
    }

    // ponytail: cache each transaction_type as slot => ['uid' => mapping row uid, 'coa' => resolved CoA uid].
    // Operational GL rows store the mapping uid so reports resolve the CURRENT CoA at read time
    // (changing a mapping auto-updates all historical rows without a backfill).
    private function loadMappingCache(string $type): void
    {
        if (!isset($this->mappingCache[$type])) {
            $this->mappingCache[$type] = [];
            foreach (TransactionCoaMapping::where('transaction_type', $type)->get() as $m) {
                $this->mappingCache[$type][$m->slot] = [
                    'uid' => $m->uid,
                    'coa' => $m->chart_of_account_uid,
                ];
            }
        }
    }

    public function coaUidForSlot(string $type, string $slot, string $fallbackKode, ?string $storeUid = null): string
    {
        $this->loadMappingCache($type);
        return $this->mappingCache[$type][$slot]['coa'] ?? $this->coaUid($fallbackKode);
    }

    public function mappingUidForSlot(string $type, string $slot, ?string $storeUid = null): ?string
    {
        $this->loadMappingCache($type);
        return $this->mappingCache[$type][$slot]['uid'] ?? null;
    }

    private function resolveModelDateTime(Model $model, ?string $businessDateCol = null): string
    {
        if ($businessDateCol && !empty($model->{$businessDateCol})) {
            $val = $model->{$businessDateCol};
            $dateStr = ($val instanceof \Carbon\CarbonInterface)
                ? $val->toDateString()
                : \Carbon\Carbon::parse($val)->toDateString();

            $timeStr = !empty($model->created_at)
                ? $model->created_at->format('H:i:s')
                : now()->format('H:i:s');

            return $dateStr . ' ' . $timeStr;
        }

        if (!empty($model->created_at)) {
            return $model->created_at->toDateTimeString();
        }

        return now()->toDateTimeString();
    }

    private function cashSlot(string $prefix, ?string $cashAccountUid): string
    {
        return $prefix . ($this->cashCoaUid($cashAccountUid) === '1-1200' ? '_bank' : '_cash');
    }

    // ponytail: cached lookup of the transfer's nomor_transfer so GL descriptions read
    // like other sources ("TRF-20260806-XXXX — Mutasi stok"). Falls back to null when the
    // referenced transfer is missing so posting never fails.
    private function transferNo(?string $referensiUid): ?string
    {
        if (!$referensiUid) {
            return null;
        }
        if (!array_key_exists($referensiUid, $this->transferNoCache)) {
            $this->transferNoCache[$referensiUid] = StockTransfer::find($referensiUid)?->nomor_transfer;
        }

        return $this->transferNoCache[$referensiUid];
    }

    private function addLine(array &$lines, string $coa, string $date, float $debit, float $credit, string $refType, ?string $refUid, string $desc, ?string $mappingUid = null): void
    {
        if ($debit == 0 && $credit == 0) {
            return;
        }

        $coaUid = Str::isUuid($coa) ? $coa : $this->coaUid($coa);

        $lines[] = [
            'chart_of_account_uid' => $coaUid,
            'transaction_coa_mapping_uid' => $mappingUid,
            'transaction_date' => $date,
            'debit' => $debit,
            'credit' => $credit,
            'reference_type' => $refType,
            'reference_uid' => $refUid,
            'description' => $desc,
        ];
    }

    // ponytail: bulk insert with generated uuids + timestamps; far faster than per-row Eloquent create()
    public function insertLines(array $lines): void
    {
        if (empty($lines)) {
            return;
        }
        
        $storeUid = \Illuminate\Support\Facades\App::bound(\App\Support\StoreContext::class) && \App\Support\StoreContext::enabled() 
            ? app(\App\Support\StoreContext::class)->uid() 
            : \App\Support\StoreContext::uid();

        $now = now();
        foreach ($lines as &$line) {
            $line['uid'] = (string) Str::uuid();
            $line['created_at'] = $now;
            $line['updated_at'] = $now;
            if (!array_key_exists('store_uid', $line) || $line['store_uid'] === null) { 
                $line['store_uid'] = $storeUid; 
            }
        }

        DB::table('general_ledger')->insert($lines);
    }

    public function clear(string $refType, ?string $refUid = null): void
    {
        $q = GeneralLedger::where('reference_type', $refType);
        if ($refUid !== null) {
            $q->where('reference_uid', $refUid);
        }
        $q->delete();
    }

    // ponytail: $withCash=false during backfill (historical cash is seeded as opening balance from
    // cash_accounts.saldo, which is a per-session snapshot not reconstructable from flows).
    public function saleLines(Sale $sale, bool $withCash = true): array
    {
        $lines = [];

        if ($sale->status !== 'completed') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($sale);
        $cash = (float) $sale->cash_amount;
        $card = (float) $sale->card_amount;
        $debt = (float) $sale->debt_amount;
        $subtotal = (float) $sale->subtotal;
        $pajak = (float) $sale->pajak;
        $diskon = (float) $sale->diskon;
        $total = $cash + $card + $debt;
        $diskonGrosir = (float) $sale->diskon_grosir;

        if ($withCash) {
            if ($cash > 0) {
                $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_cash', '1-1100'), $date, $cash, 0, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Penjualan tunai', $this->mappingUidForSlot('sale', 'sale_cash'));
            }
            if ($card > 0) {
                $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_card', '1-1200'), $date, $card, 0, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Penjualan kartu', $this->mappingUidForSlot('sale', 'sale_card'));
            }
        }
        if ($debt > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_receivable', '1-1300'), $date, $debt, 0, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Piutang usaha', $this->mappingUidForSlot('sale', 'sale_receivable'));
        }

        $subtotalKonsinyasiInternal = 0;
        $hutangPusat = 0;
        $feeKomisi = 0;
        foreach ($sale->items as $item) {
            if ($item->is_konsinyasi_internal) {
                $itemSubtotal = (float) $item->subtotal;
                $subtotalKonsinyasiInternal += $itemSubtotal;
                $pasok = (float) ($item->harga_pasok ?: 0) * (float) $item->kuantitas;
                $komisi = (float) ($item->fee_komisi_toko ?: 0);
                if ($komisi <= 0 && $itemSubtotal > $pasok) {
                    $komisi = $itemSubtotal - $pasok;
                }
                $hutangPusat += $pasok;
                $feeKomisi += $komisi;
            }
        }

        $subtotalReguler = $subtotal - $subtotalKonsinyasiInternal;
        if ($subtotalReguler > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_revenue', '4-1100'), $date, 0, $subtotalReguler, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Pendapatan penjualan', $this->mappingUidForSlot('sale', 'sale_revenue'));
        }
        if ($hutangPusat > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_internal_consignment_payable', '2-1180'), $date, 0, $hutangPusat, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Hutang titipan kas pusat', $this->mappingUidForSlot('sale', 'sale_internal_consignment_payable'));
        }
        if ($feeKomisi > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_internal_consignment_fee', '4-1300'), $date, 0, $feeKomisi, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Komisi penjualan konsinyasi', $this->mappingUidForSlot('sale', 'sale_internal_consignment_fee'));
        }

        if ($pajak > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_vat', '2-1200'), $date, 0, $pajak, 'sale', $sale->uid, $sale->nomor_transaksi . ' — PPN Penjualan', $this->mappingUidForSlot('sale', 'sale_vat'));
        }
        $totalDiskon = $diskon + $diskonGrosir;
        if ($totalDiskon > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_residual', '4-1200'), $date, $totalDiskon, 0, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Diskon penjualan', $this->mappingUidForSlot('sale', 'sale_residual'));
        } elseif ($totalDiskon < 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_residual', '4-1200'), $date, 0, -$totalDiskon, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Penyesuaian penjualan', $this->mappingUidForSlot('sale', 'sale_residual'));
        }

        $cogs = 0;
        $cogsKonsinyasi = 0;
        foreach ($sale->items as $item) {
            if ($item->is_konsinyasi_internal) {
                continue;
            }
            $itemCogs = (int) round((float) $item->harga_beli * (float) $item->kuantitas);
            $cogs += $itemCogs;
            // ponytail: konsinyasi diidentifikasi dari FK sesi (bukan flag boolean).
            // HPP konsinyasi: Dr 5-1100 / Cr 2-1150 (off-book saat terima, hutang timbul saat laku).
            if ($item->consignment_receiving_item_uid) {
                $cogsKonsinyasi += $itemCogs;
            }
        }
        if ($cogs > 0) {
            $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_cogs', '5-1100'), $date, $cogs, 0, 'sale', $sale->uid, $sale->nomor_transaksi . ' — HPP', $this->mappingUidForSlot('sale', 'sale_cogs'));

            $cogsBiasa = $cogs - $cogsKonsinyasi;
            if ($cogsBiasa > 0) {
                $this->addLine($lines, $this->coaUidForSlot('sale', 'sale_inventory', '1-1400'), $date, 0, $cogsBiasa, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Persediaan', $this->mappingUidForSlot('sale', 'sale_inventory'));
            }
            if ($cogsKonsinyasi > 0) {
                $this->addLine($lines, $this->coaUidForSlot('consignment', 'sale_consignment_ap', '2-1150'), $date, 0, $cogsKonsinyasi, 'sale', $sale->uid, $sale->nomor_transaksi . ' — Hutang konsinyasi', $this->mappingUidForSlot('consignment', 'sale_consignment_ap'));
            }
        }

        // ponytail: stamp store_uid from source model for CLI backfill
        foreach ($lines as &$ln) $ln['store_uid'] = $sale->store_uid;
        return $lines;
    }

    public function stockReceivingLines(StockReceiving $receiving): array
    {
        $lines = [];

        if ($receiving->status === 'void') {
            return $lines;
        }

        // ponytail: tanggal_terima is nullable; use now() as fallback for tests/edge cases
        $date = $this->resolveModelDateTime($receiving, 'tanggal_terima');
        $nilai = (float) $receiving->nilai_faktur;
        $sourceId = $receiving->nomor_faktur ?: $receiving->nomor_penerimaan;
        $prefix = $sourceId ? $sourceId . ' — ' : '';

        if ($nilai > 0) {
            $this->addLine($lines, $this->coaUidForSlot('stock_receiving', 'receiving_inventory', '1-1400'), $date, $nilai, 0, 'stock_receiving', $receiving->uid, $prefix . 'Persediaan', $this->mappingUidForSlot('stock_receiving', 'receiving_inventory'));
            $this->addLine($lines, $this->coaUidForSlot('stock_receiving', 'receiving_ap', '2-1100'), $date, 0, $nilai, 'stock_receiving', $receiving->uid, $prefix . 'Hutang usaha', $this->mappingUidForSlot('stock_receiving', 'receiving_ap'));
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $receiving->store_uid;
        return $lines;
    }

    public function supplierPaymentLines(SupplierPayment $payment, bool $withCash = true): array
    {
        $lines = [];

        if ($payment->status === 'void') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($payment, 'tanggal_bayar');
        $amount = (float) $payment->jumlah_bayar;

        if ($amount > 0) {
            $this->addLine($lines, $this->coaUidForSlot('supplier_payment', 'payment_ap', '2-1100'), $date, $amount, 0, 'supplier_payment', $payment->uid, $payment->nomor_pembayaran . ' — Hutang usaha', $this->mappingUidForSlot('supplier_payment', 'payment_ap'));
            if ($withCash) {
                $cashSlot = $this->cashSlot('payment', $payment->cash_account_uid);
                $this->addLine($lines, $this->coaUidForSlot('supplier_payment', $cashSlot, $this->cashCoaUid($payment->cash_account_uid)), $date, 0, $amount, 'supplier_payment', $payment->uid, $payment->nomor_pembayaran . ' — Kas', $this->mappingUidForSlot('supplier_payment', $cashSlot));
            }
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $payment->store_uid;
        return $lines;
    }

    public function consignmentPaymentLines(ConsignmentPayment $payment, bool $withCash = true): array
    {
        $lines = [];

        if ($payment->status === 'void') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($payment, 'tanggal_bayar');
        $amount = (float) $payment->jumlah_bayar;

        if ($amount > 0) {
            $this->addLine($lines, $this->coaUidForSlot('consignment_payment', 'consignment_payment_ap', '2-1150'), $date, $amount, 0, 'consignment_payment', $payment->uid, $payment->nomor_pembayaran . ' — Hutang konsinyasi', $this->mappingUidForSlot('consignment_payment', 'consignment_payment_ap'));
            if ($withCash) {
                $cashSlot = $this->cashSlot('consignment_payment', $payment->cash_account_uid);
                $this->addLine($lines, $this->coaUidForSlot('consignment_payment', $cashSlot, $this->cashCoaUid($payment->cash_account_uid)), $date, 0, $amount, 'consignment_payment', $payment->uid, $payment->nomor_pembayaran . ' — Kas', $this->mappingUidForSlot('consignment_payment', $cashSlot));
            }
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $payment->store_uid;
        return $lines;
    }

    public function expenseLines(Expense $expense, bool $withCash = true): array
    {
        $lines = [];

        if ($expense->status === 'void') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($expense, 'tanggal');
        $amount = (float) $expense->amount;

        if ($amount > 0) {
            $expense->loadMissing('category');
            $categoryCoaUid = $expense->category?->chart_of_account_uid;

            if ($categoryCoaUid) {
                $debitCoa = $categoryCoaUid;
                $debitMappingUid = null;
                $debitDesc = $expense->nomor_pengeluaran . ' — ' . ($expense->category?->nama ?: 'Beban operasional');
            } else {
                $debitCoa = $this->coaUidForSlot('expense', 'expense_account', '5-3100', $expense->store_uid);
                $debitMappingUid = $this->mappingUidForSlot('expense', 'expense_account', $expense->store_uid);
                $debitDesc = $expense->nomor_pengeluaran . ' — Beban operasional';
            }

            $this->addLine($lines, $debitCoa, $date, $amount, 0, 'expense', $expense->uid, $debitDesc, $debitMappingUid);
            if ($withCash) {
                $cashSlot = $this->cashSlot('expense', $expense->cash_account_uid);
                $this->addLine($lines, $this->coaUidForSlot('expense', $cashSlot, $this->cashCoaUid($expense->cash_account_uid), $expense->store_uid), $date, 0, $amount, 'expense', $expense->uid, $expense->nomor_pengeluaran . ' — Kas', $this->mappingUidForSlot('expense', $cashSlot, $expense->store_uid));
            }
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $expense->store_uid;
        return $lines;
    }

    // ponytail: member payment reduces AR (1-1200). 
    // Cash side handles Debit Kas using the selected cash_account_uid.
    public function memberPaymentLines(MemberPayment $payment, bool $withCash = true): array
    {
        $lines = [];

        if ($payment->status === 'void') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($payment, 'tanggal_bayar');
        $reduction = (float) $payment->hutang_sebelum - (float) $payment->hutang_sesudah;
        if ($reduction > 0) {
            $this->addLine($lines, $this->coaUidForSlot('member_payment', 'memberpayment_receivable', '1-1300'), $date, 0, $reduction, 'member_payment', $payment->uid, $payment->nomor_pembayaran . ' — Piutang usaha', $this->mappingUidForSlot('member_payment', 'memberpayment_receivable'));
            if ($withCash) {
                $cashSlot = $this->cashSlot('memberpayment', $payment->cash_account_uid);
                $this->addLine($lines, $this->coaUidForSlot('member_payment', $cashSlot, $this->cashCoaUid($payment->cash_account_uid)), $date, $reduction, 0, 'member_payment', $payment->uid, $payment->nomor_pembayaran . ' — Kas', $this->mappingUidForSlot('member_payment', $cashSlot));
            }
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $payment->store_uid;
        return $lines;
    }

    // ponytail: purchase return reduces AP (2-1000); non-refund settlements also return inventory (1-1300).
    // Refund settlements use the settlement's cash_account_uid for Debit Kas.
    public function purchaseReturnLines(PurchaseReturn $return, bool $withCash = true): array
    {
        $lines = [];

        if ($return->status !== 'completed') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($return, 'tanggal_retur');
        foreach ($return->settlements as $settlement) {
            if ($settlement->status === 'void') {
                continue;
            }
            $amount = (float) $settlement->amount;
            if ($amount <= 0) {
                continue;
            }
            $this->addLine($lines, $this->coaUidForSlot('purchase_return', 'return_ap', '2-1100'), $date, $amount, 0, 'purchase_return', $return->uid, $return->nomor_retur . ' — Hutang usaha', $this->mappingUidForSlot('purchase_return', 'return_ap'));
            if ($settlement->resolution_type !== 'refund') {
                $this->addLine($lines, $this->coaUidForSlot('purchase_return', 'return_inventory', '1-1400'), $date, 0, $amount, 'purchase_return', $return->uid, $return->nomor_retur . ' — Persediaan', $this->mappingUidForSlot('purchase_return', 'return_inventory'));
            } elseif ($withCash) {
                $cashSlot = $this->cashSlot('return', $settlement->cash_account_uid);
                $this->addLine($lines, $this->coaUidForSlot('purchase_return', $cashSlot, $this->cashCoaUid($settlement->cash_account_uid)), $date, 0, $amount, 'purchase_return', $return->uid, $return->nomor_retur . ' — Kas (refund)', $this->mappingUidForSlot('purchase_return', $cashSlot));
            }
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $return->store_uid;
        return $lines;
    }

    // ponytail: cash side of a CashLedger row. Skips 'sales'/'supplier_payment'/'debt_payment'/'purchase_return_refund' (their transaction
    // observers already post cash) and 'cash_drawer_open'/'cash_drawer_close' (session lifecycle entries).
    // Used by the observer for transfers + manual cash adjustments.
    public function cashLedgerLines(CashLedger $l): array
    {
        $lines = [];

        // ponytail: skip categories whose GL entries are posted by their own source models
        // (saleLines, expenseLines, supplierPaymentLines, etc.). cash_out is an Expense
        // variant whose GL is already posted by expenseLines — including it here would
        // double-count the cash credit. consignment_payment is posted by
        // consignmentPaymentLines (void payment is blocked, so no void variant exists).
        if (in_array($l->kategori, ['sales', 'supplier_payment', 'consignment_payment', 'remittance', 'expense', 'debt_payment', 'purchase_return_refund', 'transfer_manual', 'cash_drawer_open', 'cash_drawer_close', 'cash_in', 'cash_out', 'asset_purchase', 'asset_sale'], true)) {
            return $lines;
        }

        $amount = (float) $l->amount;
        if ($amount == 0) {
            return $lines;
        }

        $date = $this->resolveModelDateTime($l);
        $cashSlot = $this->cashSlot('cashledger', $l->cash_account_uid);
        $coa = $this->coaUidForSlot('cash_ledger', $cashSlot, $this->cashCoaUid($l->cash_account_uid));
        $debit = $amount > 0 ? $amount : 0;
        $credit = $amount < 0 ? -$amount : 0;
        $this->addLine($lines, $coa, $date, $debit, $credit, 'cash_ledger', $l->uid, 'Kas (' . $l->kategori . ')', $this->mappingUidForSlot('cash_ledger', $cashSlot));

        // ponytail: cash drawer shortage/overage get their own GL lines
        // so the drawer shortfall/surplus is tracked as expense/revenue, not just a cash delta.
        if ($l->kategori === 'shortage') {
            $this->addLine($lines, $this->coaUidForSlot('cash_ledger', 'cashledger_shortage', '5-6100'), $date, $credit, 0, 'cash_ledger', $l->uid, 'Kekurangan Kas', $this->mappingUidForSlot('cash_ledger', 'cashledger_shortage'));
        } elseif ($l->kategori === 'overage') {
            $this->addLine($lines, $this->coaUidForSlot('cash_ledger', 'cashledger_overage', '4-2300'), $date, 0, $debit, 'cash_ledger', $l->uid, 'Kelebihan Kas', $this->mappingUidForSlot('cash_ledger', 'cashledger_overage'));
        } elseif ($l->chart_of_account_uid) {
            // Counterbalancing GL entry for manual debit/credit or custom cash movements
            $this->addLine(
                $lines,
                $l->chart_of_account_uid,
                $date,
                $credit, // If cash was credited ($amount < 0), balancing account is debited
                $debit,  // If cash was debited ($amount > 0), balancing account is credited
                'cash_ledger',
                $l->uid,
                'Pengimbang Kas (' . $l->kategori . ')'
            );
        } elseif ($l->kategori === 'debt_payment_void') {
            // ponytail: member payment void = cash refund (credit), restore AR (debit 1-1300)
            $pfx = $l->memberPayment?->nomor_pembayaran ? $l->memberPayment->nomor_pembayaran . ' — ' : '';
            $this->addLine($lines, $this->coaUidForSlot('member_payment', 'memberpayment_receivable', '1-1300'), $date, $credit, 0, 'cash_ledger', $l->uid, $pfx . 'Piutang usaha (void)', $this->mappingUidForSlot('member_payment', 'memberpayment_receivable'));
        } elseif ($l->kategori === 'supplier_payment_void') {
            // ponytail: supplier payment void = cash returned (debit), restore AP (credit 2-1100)
            $pfx = $l->supplierPayment?->nomor_pembayaran ? $l->supplierPayment->nomor_pembayaran . ' — ' : '';
            $this->addLine($lines, $this->coaUidForSlot('supplier_payment', 'payment_ap', '2-1100'), $date, 0, $debit, 'cash_ledger', $l->uid, $pfx . 'Hutang usaha (void)', $this->mappingUidForSlot('supplier_payment', 'payment_ap'));
        } elseif ($l->kategori === 'expense_void') {
            // ponytail: expense void = cash returned (debit), reverse expense (credit 5-xxxx)
            $l->loadMissing('expense.category');
            $pfx = $l->expense?->nomor_pengeluaran ? $l->expense->nomor_pengeluaran . ' — ' : '';
            $catCoa = $l->expense?->category?->chart_of_account_uid;
            if ($catCoa) {
                $this->addLine($lines, $catCoa, $date, 0, $debit, 'cash_ledger', $l->uid, $pfx . 'Beban (void)', null);
            } else {
                $coaBeban = $l->coa_uid ?? $this->coaUidForSlot('expense', 'expense_beban', '5-3100');
                $this->addLine($lines, $coaBeban, $date, 0, $debit, 'cash_ledger', $l->uid, $pfx . 'Beban (void)', $this->mappingUidForSlot('expense', 'expense_beban'));
            }
        } elseif ($l->kategori === 'sale_void') {
            // ponytail: sale void = cash refund (credit), reverse revenue (debit 4-1100)
            $pfx = $l->sale?->nomor_transaksi ? $l->sale->nomor_transaksi . ' — ' : '';
            $coaPenjualan = $this->coaUidForSlot('sale', 'sale_revenue', '4-1100');
            $this->addLine($lines, $coaPenjualan, $date, $credit, 0, 'cash_ledger', $l->uid, $pfx . 'Pendapatan (void)', $this->mappingUidForSlot('sale', 'sale_revenue'));
        } elseif ($l->kategori === 'asset_purchase_void') {
            $px = $l->asset?->nomor_aset ? $l->asset->nomor_aset . ' — ' : '';
            $assetCoa = $l->asset?->category?->coa_asset_uid ?: '1-2300';
            // ponytail: asset purchase void = cash returned (debit Kas), reverse asset (credit CoA Aset)
            $this->addLine($lines, $assetCoa, $date, 0, $debit, 'cash_ledger', $l->uid, $px . 'Aset (void)');
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $l->store_uid;
        return $lines;
    }

    public function assetLines(Asset $asset, bool $withCash = true): array
    {
        $lines = [];

        if (in_array($asset->status, ['dihapus', 'void'], true)) {
            return $lines;
        }

        if ($asset->sumber_perolehan === 'existing') {
            return $lines;
        }

        $amount = (float) $asset->harga_perolehan;
        if ($amount <= 0) {
            return $lines;
        }

        $date = $this->resolveModelDateTime($asset, 'tanggal_perolehan');
        $px = $asset->nomor_aset . ' — ';
        $assetCoa = $asset->category?->coa_asset_uid;
        if (!$assetCoa) {
            return $lines;
        }

        // Debit: CoA Aset Kategori (e.g. 1-1500 Peralatan, 1-1600 Kendaraan, 1-1700 Gedung)
        $this->addLine($lines, $assetCoa, $date, $amount, 0, 'asset_acquisition', $asset->uid, $px . $asset->nama);

        if ($asset->sumber_perolehan === 'kas' && $withCash && $asset->cash_account_uid) {
            // Kredit: Kas / Bank
            $cashSlot = $this->cashSlot('asset', $asset->cash_account_uid);
            $this->addLine($lines, $this->coaUidForSlot('asset_acquisition', $cashSlot, $this->cashCoaUid($asset->cash_account_uid), $asset->store_uid), $date, 0, $amount, 'asset_acquisition', $asset->uid, $px . 'Kas (Perolehan Aset)', $this->mappingUidForSlot('asset_acquisition', $cashSlot, $asset->store_uid));
        } elseif ($asset->sumber_perolehan === 'non_kas' && $asset->offset_coa_uid) {
            // Kredit: Akun Pengimbang (Modal 3-1000, Hutang, dsb)
            $this->addLine($lines, $asset->offset_coa_uid, $date, 0, $amount, 'asset_acquisition', $asset->uid, $px . 'Non-Kas (Perolehan Aset)');
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $asset->store_uid;
        return $lines;
    }

    public function assetPenyusutanLines(AssetPenyusutan $pys): array
    {
        $lines = [];

        $amount = (float) $pys->nominal;
        if ($amount <= 0) {
            return $lines;
        }

        $asset = $pys->asset;
        if (!$asset || !$asset->category) {
            return $lines;
        }

        $date = $this->resolveModelDateTime($pys, 'tanggal');
        $px = $pys->nomor_transaksi . ' (' . $asset->nomor_aset . ') — ';
        $bebanCoa = $asset->category->coa_beban_penyusutan_uid;
        $akumulasiCoa = $asset->category->coa_akumulasi_penyusutan_uid;

        if ($bebanCoa && $akumulasiCoa) {
            // Debit: Beban Penyusutan (5-14xx)
            $this->addLine($lines, $bebanCoa, $date, $amount, 0, 'asset_penyusutan', $pys->uid, $px . 'Beban Penyusutan ' . $asset->nama);
            // Kredit: Akumulasi Penyusutan (1-1xx9)
            $this->addLine($lines, $akumulasiCoa, $date, 0, $amount, 'asset_penyusutan', $pys->uid, $px . 'Akumulasi Penyusutan ' . $asset->nama);
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $pys->store_uid ?: $asset->store_uid;
        return $lines;
    }

    public function assetSaleLines(Asset $asset, bool $withCash = true): array
    {
        $lines = [];

        if ($asset->status !== 'dijual' || !$asset->tanggal_jual) {
            return $lines;
        }

        $category = $asset->category;
        if (!$category) {
            return $lines;
        }

        $assetCoa = $category->coa_asset_uid;
        $akumulasiCoa = $category->coa_akumulasi_penyusutan_uid;
        if (!$assetCoa || !$akumulasiCoa) {
            return $lines;
        }

        $date = $this->resolveModelDateTime($asset, 'tanggal_jual');
        $px = $asset->nomor_aset . ' — ';
        $hargaPerolehan = (float) $asset->harga_perolehan;
        $nilaiBukuSaatJual = (float) ($asset->nilai_buku_saat_jual ?? 0);
        $nominalJual = (float) ($asset->nominal_jual ?? 0);
        $selisihJual = (float) ($asset->selisih_jual ?? ($nominalJual - $nilaiBukuSaatJual));

        // Tahap 1: Naikkan akumulasi penyusutan sebesar sisa nilai buku (jika > 0)
        // Kredit Akumulasi Penyusutan sebesar sisa nilai buku (agar akumulasi = harga perolehan)
        if ($nilaiBukuSaatJual > 0) {
            $this->addLine($lines, $akumulasiCoa, $date, 0, $nilaiBukuSaatJual, 'asset_sale', $asset->uid, $px . 'Penyesuaian Nilai Buku Aset (Penjualan)');
        }

        // Tahap 2: Set akun aset & akumulasi jadi 0 - 0
        // Debit Akumulasi Penyusutan (harga perolehan), Kredit Akun Aset (harga perolehan)
        if ($hargaPerolehan > 0) {
            $this->addLine($lines, $akumulasiCoa, $date, $hargaPerolehan, 0, 'asset_sale', $asset->uid, $px . 'Penutupan Akumulasi Penyusutan (Penjualan)');
            $this->addLine($lines, $assetCoa, $date, 0, $hargaPerolehan, 'asset_sale', $asset->uid, $px . 'Penutupan Harga Perolehan Aset (Penjualan)');
        }

        // Tahap 3: Penerimaan kas & penyeimbang selisih
        // Debit Kas/Bank (nominal jual)
        if ($nominalJual > 0 && $withCash && $asset->jual_cash_account_uid) {
            $cashSlot = $this->cashSlot('asset_sale', $asset->jual_cash_account_uid);
            $this->addLine($lines, $this->coaUidForSlot('asset_sale', $cashSlot, $this->cashCoaUid($asset->jual_cash_account_uid), $asset->store_uid), $date, $nominalJual, 0, 'asset_sale', $asset->uid, $px . 'Kas (Penjualan Aset)', $this->mappingUidForSlot('asset_sale', $cashSlot, $asset->store_uid));
        }

        // Penyeimbang selisih:
        // Jika Untung ($selisihJual > 0): Kredit akun penyeimbang (Pendapatan / Modal)
        // Jika Rugi ($selisihJual < 0): Debit akun penyeimbang (Beban)
        if ($selisihJual > 0 && $asset->jual_offset_coa_uid) {
            $this->addLine($lines, $asset->jual_offset_coa_uid, $date, 0, $selisihJual, 'asset_sale', $asset->uid, $px . 'Keuntungan Penjualan Aset');
        } elseif ($selisihJual < 0 && $asset->jual_offset_coa_uid) {
            $this->addLine($lines, $asset->jual_offset_coa_uid, $date, abs($selisihJual), 0, 'asset_sale', $asset->uid, $px . 'Kerugian Penjualan Aset');
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $asset->store_uid;
        return $lines;
    }

    public function postAssetSale(Asset $asset): void
    {
        $refType = 'asset_sale';
        $this->clear($refType, $asset->uid);

        if ($this->isVoided($asset) || $asset->status !== 'dijual') {
            return;
        }

        $lines = $this->assetSaleLines($asset);
        $this->insertLines($lines);
        $this->linkReferenceGroup($refType, $asset->uid);
    }

    // ponytail: both adjustment (manual) and opname (stocktaking) follow the same
    // accounting: surplus (qty > 0) debits inventory & credits surplus; loss (qty < 0)
    // debits loss & credits inventory. Value = |kuantitas| × harga_beli_avg.
    // Transfer movements (transfer_out/transfer_in) intentionally produce NO GL lines
    // — moving inventory between stores doesn't create or destroy value.
    public function stockMovementLines(StockMovement $movement): array
    {
        $lines = [];

        if (!in_array($movement->tipe, ['adjustment', 'opname', 'transfer_out', 'transfer_in', 'transfer_loss'], true)) {
            return $lines;
        }

        $product = $movement->product;
        if (!$product || $product->is_jasa) {
            return $lines;
        }

        $kuantitas = (float) $movement->kuantitas;
        if ($kuantitas == 0) {
            return $lines;
        }

        $stockRecord = $product->stockPriceRecord($movement->store_uid);
        $hargaPokok = (float) ($stockRecord->harga_beli_avg ?: $stockRecord->harga_beli ?: 0);
        if ($hargaPokok <= 0) {
            return $lines;
        }

        $nilai = $kuantitas * $hargaPokok;
        $date = $this->resolveModelDateTime($movement);

        // ponytail: in-transit transfer posting — moving inventory between stores doesn't
        // create/destroy value, so each side offsets against 1-1600 Mutasi Stok Antartoko
        // (Dr Persediaan / Cr Mutasi when goods arrive, Dr Mutasi / Cr Persediaan when they
        // leave; cancel also uses transfer_out with positive qty = goods return).
        if (in_array($movement->tipe, ['transfer_out', 'transfer_in'], true)) {
            if ($movement->referensi_tipe === 'stock_transfer' && $movement->referensi_uid) {
                $transfer = StockTransfer::find($movement->referensi_uid);
                if ($transfer && $transfer->tipe_transfer === 'konsinyasi_internal') {
                    return $lines;
                }
            }

            // ponytail: resolve COA from the movement's own store, not the acting
            // StoreContext — koreksi posts transfer_in at the destination while the
            // source store is validating, so the COA must come from the destination.
            $mutasi = $this->coaUidForSlot('stock_movement', 'movement_intransit', '1-1350', $movement->store_uid);
            $inventory = $this->coaUidForSlot('stock_movement', 'movement_inventory', '1-1400', $movement->store_uid);
            $mutasiUid = $this->mappingUidForSlot('stock_movement', 'movement_intransit', $movement->store_uid);
            $invUid = $this->mappingUidForSlot('stock_movement', 'movement_inventory', $movement->store_uid);
            $prefix = $this->transferNo($movement->referensi_uid);

            if ($kuantitas < 0) {
                $this->addLine($lines, $mutasi, $date, -$nilai, 0, 'stock_movement', $movement->uid, $prefix . 'Mutasi stok', $mutasiUid);
                $this->addLine($lines, $inventory, $date, 0, -$nilai, 'stock_movement', $movement->uid, $prefix . 'Persediaan', $invUid);
            } else {
                $this->addLine($lines, $inventory, $date, $nilai, 0, 'stock_movement', $movement->uid, $prefix . 'Persediaan', $invUid);
                $this->addLine($lines, $mutasi, $date, 0, $nilai, 'stock_movement', $movement->uid, $prefix . 'Mutasi stok', $mutasiUid);
            }

            foreach ($lines as &$ln) $ln['store_uid'] = $movement->store_uid;
            return $lines;
        }

        // ponytail: goods lost in transit (rejected/shortfall that never returns to source):
        // Dr Beban Selisih Persediaan (5-1300) / Cr Mutasi — closes the in-transit balance
        // that transfer_out opened and never gets received.
        if ($movement->tipe === 'transfer_loss') {
            $nilaiAbs = -$nilai; // kuantitas negatif
            $prefix = $this->transferNo($movement->referensi_uid);
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_loss', '5-1300', $movement->store_uid), $date, $nilaiAbs, 0, 'stock_movement', $movement->uid, $prefix . 'Penyesuaian stok transfer -', $this->mappingUidForSlot('stock_movement', 'movement_loss', $movement->store_uid));
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_intransit', '1-1350', $movement->store_uid), $date, 0, $nilaiAbs, 'stock_movement', $movement->uid, $prefix . 'Mutasi stok', $this->mappingUidForSlot('stock_movement', 'movement_intransit', $movement->store_uid));

            foreach ($lines as &$ln) $ln['store_uid'] = $movement->store_uid;
            return $lines;
        }

        if ($nilai > 0) {
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_inventory', '1-1400'), $date, $nilai, 0, 'stock_movement', $movement->uid, 'Persediaan', $this->mappingUidForSlot('stock_movement', 'movement_inventory'));
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_surplus', '4-2200'), $date, 0, $nilai, 'stock_movement', $movement->uid, 'Penyesuaian stok +', $this->mappingUidForSlot('stock_movement', 'movement_surplus'));
        } else {
            $nilaiAbs = -$nilai;
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_loss', '5-1300'), $date, $nilaiAbs, 0, 'stock_movement', $movement->uid, 'Penyesuaian stok -', $this->mappingUidForSlot('stock_movement', 'movement_loss'));
            $this->addLine($lines, $this->coaUidForSlot('stock_movement', 'movement_inventory', '1-1400'), $date, 0, $nilaiAbs, 'stock_movement', $movement->uid, 'Persediaan', $this->mappingUidForSlot('stock_movement', 'movement_inventory'));
        }

        foreach ($lines as &$ln) $ln['store_uid'] = $movement->store_uid;
        return $lines;
    }

    // ponytail: production converts raw-material value into finished-goods value (+ optional reject loss).
    // Finished goods (Debit 1-1400) + Reject loss (Debit 5-6500) = Raw materials (Credit 1-1400).
    // Biaya tambahan/langsung batch dicatat terpisah melalui Expense + CashLedger (tidak masuk HPP maupun 2-1100).
    public function postProduction(Production $production): void
    {
        $outputs = $production->outputs()->get();

        $totalOutputHpp = (int) round((float) $outputs->sum('subtotal_hpp'));
        $totalRejectLoss = (int) round((float) $outputs->sum('nilai_reject'));

        if ($totalOutputHpp <= 0 && $totalRejectLoss <= 0) {
            $totalOutputHpp = (int) round((float) $production->total_biaya_bahan);
        }

        if ($totalOutputHpp <= 0 && $totalRejectLoss <= 0) {
            return;
        }

        $date = $production->tanggal?->toDateString() ?? $production->created_at->toDateString();
        $prefix = $production->nomor_produksi . ' — ';

        $lines = [];
        $coaInventory = $this->coaUidForSlot('production', 'production_inventory', '1-1400', $production->store_uid);
        $mappingInvUid = $this->mappingUidForSlot('production', 'production_inventory', $production->store_uid);

        // 1. Finished goods received (good qty only): Debit Persediaan Barang Jadi
        if ($totalOutputHpp > 0) {
            $this->addLine($lines, $coaInventory, $date, $totalOutputHpp, 0, 'production', $production->uid, $prefix . 'Persediaan barang jadi', $mappingInvUid);
        }

        // 1b. Reject loss (Keputusan 6.5): Debit Beban Kerugian Reject Produksi
        if ($totalRejectLoss > 0) {
            $coaRejectLoss = $this->coaUidForSlot('production', 'production_reject_loss', '5-6500', $production->store_uid);
            $mappingRejectUid = $this->mappingUidForSlot('production', 'production_reject_loss', $production->store_uid);
            $this->addLine($lines, $coaRejectLoss, $date, $totalRejectLoss, 0, 'production', $production->uid, $prefix . 'Beban kerugian reject produksi', $mappingRejectUid);
        }

        // 2. Raw materials consumed: Credit Persediaan Bahan Baku
        $totalMaterial = (int) round((float) $production->total_biaya_bahan);
        if ($totalMaterial > 0) {
            $this->addLine($lines, $coaInventory, $date, 0, $totalMaterial, 'production', $production->uid, $prefix . 'Persediaan bahan baku terpakai', $mappingInvUid);
        }

        // 3. Balance check: if there is any minor rounding difference, balance against dedicated rounding CoAs
        $totalDebit = array_sum(array_column($lines, 'debit'));
        $totalCredit = array_sum(array_column($lines, 'credit'));
        $diff = $totalDebit - $totalCredit;

        if (abs($diff) > 0) {
            if ($diff > 0) {
                // Debit (Barang Jadi) > Credit (Bahan + Biaya) -> Credit Pendapatan Selisih Pembulatan Produksi
                $coaRoundingGain = $this->coaUidForSlot('production', 'production_rounding_gain', '4-2400', $production->store_uid);
                $mappingGainUid = $this->mappingUidForSlot('production', 'production_rounding_gain', $production->store_uid);
                $this->addLine($lines, $coaRoundingGain, $date, 0, $diff, 'production', $production->uid, $prefix . 'Pendapatan selisih pembulatan produksi', $mappingGainUid);
            } else {
                // Debit (Barang Jadi) < Credit (Bahan + Biaya) -> Debit Beban Selisih Pembulatan Produksi
                $coaRoundingLoss = $this->coaUidForSlot('production', 'production_rounding_loss', '5-6400', $production->store_uid);
                $mappingLossUid = $this->mappingUidForSlot('production', 'production_rounding_loss', $production->store_uid);
                $this->addLine($lines, $coaRoundingLoss, $date, -$diff, 0, 'production', $production->uid, $prefix . 'Beban selisih pembulatan produksi', $mappingLossUid);
            }
        }

        if ($production->store_uid) {
            foreach ($lines as &$ln) {
                $ln['store_uid'] = $production->store_uid;
            }
            unset($ln);
        }

        $this->insertLines($lines);
    }

    public function storeRemittanceLines(StoreRemittance $remittance): array
    {
        $lines = [];

        if ($remittance->status !== 'verified') {
            return $lines;
        }

        $date = $this->resolveModelDateTime($remittance, 'verified_at');
        $nominal = (float) $remittance->nominal_disetor;
        if ($nominal <= 0) {
            return $lines;
        }

        $sourceAccount = $remittance->sourceCashAccount;
        $destAccount = $remittance->destinationCashAccount;

        $sourceCoa = $sourceAccount?->chart_of_account_uid
            ?: $this->coaUidForSlot('store_remittance', 'remittance_cash', '1-1100', $remittance->store_uid);
        $destCoa = $destAccount?->chart_of_account_uid
            ?: $this->coaUidForSlot('store_remittance', 'remittance_bank', '1-1200', $remittance->store_uid_dest);

        $payableCoa = $this->coaUidForSlot('store_remittance', 'remittance_payable', '2-1180', $remittance->store_uid);
        $revenueCoa = $this->coaUidForSlot('store_remittance', 'remittance_central_revenue', '4-1100', $remittance->store_uid_dest);

        $lines[] = [
            'chart_of_account_uid' => $payableCoa,
            'transaction_date' => $date,
            'debit' => $nominal,
            'credit' => 0,
            'reference_type' => 'store_remittance',
            'reference_uid' => $remittance->uid,
            'description' => $remittance->nomor_remittance . ' — Pelunasan titipan kas ke pusat',
            'transaction_coa_mapping_uid' => $this->mappingUidForSlot('store_remittance', 'remittance_payable', $remittance->store_uid),
            'store_uid' => $remittance->store_uid,
        ];
        $lines[] = [
            'chart_of_account_uid' => $sourceCoa,
            'transaction_date' => $date,
            'debit' => 0,
            'credit' => $nominal,
            'reference_type' => 'store_remittance',
            'reference_uid' => $remittance->uid,
            'description' => $remittance->nomor_remittance . ' — Setoran kas ke pusat',
            'transaction_coa_mapping_uid' => $this->mappingUidForSlot('store_remittance', 'remittance_cash', $remittance->store_uid),
            'store_uid' => $remittance->store_uid,
        ];

        $lines[] = [
            'chart_of_account_uid' => $destCoa,
            'transaction_date' => $date,
            'debit' => $nominal,
            'credit' => 0,
            'reference_type' => 'store_remittance',
            'reference_uid' => $remittance->uid,
            'description' => $remittance->nomor_remittance . ' — Penerimaan setoran cabang',
            'transaction_coa_mapping_uid' => $this->mappingUidForSlot('store_remittance', 'remittance_bank', $remittance->store_uid_dest),
            'store_uid' => $remittance->store_uid_dest,
        ];
        $lines[] = [
            'chart_of_account_uid' => $revenueCoa,
            'transaction_date' => $date,
            'debit' => 0,
            'credit' => $nominal,
            'reference_type' => 'store_remittance',
            'reference_uid' => $remittance->uid,
            'description' => $remittance->nomor_remittance . ' — Pendapatan penjualan setoran cabang',
            'transaction_coa_mapping_uid' => $this->mappingUidForSlot('store_remittance', 'remittance_central_revenue', $remittance->store_uid_dest),
            'store_uid' => $remittance->store_uid_dest,
        ];

        return $lines;
    }

    // ponytail: a voided source must leave NO GL rows. Soft-void types set status='void'
    // or voided_at; hard-deleted types are cleared via the observer's deleted() event.
    private function isVoided(Model $model): bool
    {
        if (($model->status ?? null) === 'void') {
            return true;
        }
        if ($model->voided_at ?? null) {
            return true;
        }
        return false;
    }

    // Observer entry point: clear existing lines for this record, then insert fresh ones.
    public function post(Model $model): void
    {
        $lines = match (true) {
            $model instanceof Sale => $this->saleLines($model),
            $model instanceof StockReceiving => $this->stockReceivingLines($model),
            $model instanceof SupplierPayment => $this->supplierPaymentLines($model),
            $model instanceof ConsignmentPayment => $this->consignmentPaymentLines($model),
            $model instanceof StoreRemittance => $this->storeRemittanceLines($model),
            $model instanceof Expense => $this->expenseLines($model),
            $model instanceof MemberPayment => $this->memberPaymentLines($model),
            $model instanceof PurchaseReturn => $this->purchaseReturnLines($model),
            $model instanceof CashLedger => $this->cashLedgerLines($model),
            $model instanceof StockMovement => $this->stockMovementLines($model),
            $model instanceof Asset => $this->assetLines($model),
            $model instanceof AssetPenyusutan => $this->assetPenyusutanLines($model),
            default => [],
        };

        $refType = match (true) {
            $model instanceof Sale => 'sale',
            $model instanceof StockReceiving => 'stock_receiving',
            $model instanceof SupplierPayment => 'supplier_payment',
            $model instanceof ConsignmentPayment => 'consignment_payment',
            $model instanceof StoreRemittance => 'store_remittance',
            $model instanceof Expense => 'expense',
            $model instanceof MemberPayment => 'member_payment',
            $model instanceof PurchaseReturn => 'purchase_return',
            $model instanceof CashLedger => 'cash_ledger',
            $model instanceof StockMovement => 'stock_movement',
            $model instanceof Asset => 'asset_acquisition',
            $model instanceof AssetPenyusutan => 'asset_penyusutan',
        };

        $this->clear($refType, $model->uid);

        // ponytail: voided source -> keep rows cleared, don't re-post. Mirrors ManualJournal
        // (reports filter status='posted'); closes the PurchaseReturn gap and unifies all types.
        if ($this->isVoided($model)) {
            return;
        }

        $this->insertLines($lines);
        $this->linkReferenceGroup($refType, $model->uid);
    }

    public function postTransfer(CashAccount $from, CashAccount $to, int $amount, string $groupUid): void
    {
        $refType = 'cash_ledger';

        GeneralLedger::where('reference_type', $refType)
            ->where('reference_uid', $groupUid)
            ->delete();

        $this->insertLines($this->transferLines($from, $to, $amount, $groupUid));
        $this->linkReferenceGroup($refType, $groupUid);
    }

    private function transferLines(CashAccount $from, CashAccount $to, int $amount, string $groupUid): array
    {
        $lines = [];
        $date = now()->toDateTimeString();
        $desc = "Transfer: {$from->nama} → {$to->nama}";

        $fromSlot = $this->cashSlot('cashledger', $from->uid);
        $toSlot = $this->cashSlot('cashledger', $to->uid);

        $fromCoaUid = $this->coaUidForSlot('cash_ledger', $fromSlot, $this->cashCoaUid($from->uid));
        $toCoaUid = $this->coaUidForSlot('cash_ledger', $toSlot, $this->cashCoaUid($to->uid));

        if ($fromCoaUid === $toCoaUid) {
            return [];
        }

        $this->addLine($lines, $toCoaUid, $date, $amount, 0, 'cash_ledger', $groupUid, $desc, $this->mappingUidForSlot('cash_ledger', $toSlot));
        $this->addLine($lines, $fromCoaUid, $date, 0, $amount, 'cash_ledger', $groupUid, $desc, $this->mappingUidForSlot('cash_ledger', $fromSlot));

        return $lines;
    }

    // ponytail: link a group of GL rows that share a reference (e.g. a sale creates
    // matching debit+credit). Sets balance_reference_uid = first row's uid
    // on all rows in the group, marking them as "balanced together".
    // BelongsToStore auto-scopes the Eloquent query — safe for multistore.
    public function linkReferenceGroup(string $refType, ?string $refUid = null): void
    {
        $rows = GeneralLedger::where('reference_type', $refType)
            ->whereNull('balance_reference_uid')
            ->when($refUid !== null, fn($q) => $q->where('reference_uid', $refUid))
            ->when($refUid === null, fn($q) => $q->whereNull('reference_uid'))
            ->get(['uid', 'debit', 'credit']);

        if ($rows->count() < 2 || round((float) $rows->sum('debit'), 2) !== round((float) $rows->sum('credit'), 2)) {
            return;
        }

        DB::table('general_ledger')
            ->whereIn('uid', $rows->pluck('uid'))
            ->update(['balance_reference_uid' => $rows->first()->uid]);
    }

    // ponytail: bulk-link unlinked general_ledger rows by reference group.
    // Called from artisan backfill + ledger:link-pending.
    // Uses single-pass PostgreSQL UPDATE on production; falls back to PHP loop on SQLite.
    // MULTISTORE: when StoreContext is bound (HTTP), filter by store_uid.
    // In CLI (no StoreContext), link globally (backfill runs for all stores).
    public function linkPending(int $maxGroups = 0): int
    {
        $storeUid = \Illuminate\Support\Facades\App::bound(StoreContext::class) && StoreContext::enabled()
            ? app(StoreContext::class)->uid()
            : null;

        if (DB::getDriverName() === 'pgsql') {
            return $this->linkPendingPostgres($maxGroups, $storeUid);
        }

        // ponytail: PHP fallback for SQLite (tests) and MySQL.
        $linked = 0;

        $query = DB::table('general_ledger')
            ->whereNull('balance_reference_uid')
            ->when($storeUid, fn($q) => $q->where('store_uid', $storeUid))
            ->select('reference_type', 'reference_uid')
            ->selectRaw('COUNT(*) as cnt')
            ->groupBy('reference_type', 'reference_uid')
            ->orderBy('reference_type')
            ->orderBy('reference_uid');

        if ($maxGroups > 0) {
            $query->limit($maxGroups);
        }

        $groups = $query->get();

        foreach ($groups as $group) {
            $uids = GeneralLedger::where('reference_type', $group->reference_type)
                ->when($group->reference_uid !== null, fn($q) => $q->where('reference_uid', $group->reference_uid))
                ->when($group->reference_uid === null, fn($q) => $q->whereNull('reference_uid'))
                ->whereNull('balance_reference_uid')
                ->when($storeUid, fn($q) => $q->where('store_uid', $storeUid))
                ->pluck('uid')
                ->toArray();

            if (count($uids) >= 2) {
                $rows = GeneralLedger::whereIn('uid', $uids)->get(['uid', 'debit', 'credit']);
                if (round((float) $rows->sum('debit'), 2) === round((float) $rows->sum('credit'), 2)) {
                    $first = $uids[0];
                    DB::table('general_ledger')
                        ->whereIn('uid', $uids)
                        ->update(['balance_reference_uid' => $first]);
                    $linked += count($uids);
                }
            }
        }

        return $linked;
    }

    // ponytail: MIN(uid) replaces array_agg for cheaper aggregate; split IS NOT DISTINCT FROM 
    // so PostgreSQL can use partial index on (balance_reference_uid, reference_type, reference_uid).
    private function linkPendingPostgres(int $maxGroups, ?string $storeUid): int
    {
        $limitClause = $maxGroups > 0 ? "LIMIT {$maxGroups}" : '';
        $storeFilter = $storeUid ? "AND store_uid = '" . $storeUid . "'" : '';

        $countSql = <<<SQL
            SELECT COUNT(*) as group_count FROM (
                SELECT 1
                FROM general_ledger
                WHERE balance_reference_uid IS NULL {$storeFilter}
                GROUP BY reference_type, reference_uid
                HAVING COUNT(*) >= 2 
                   AND ROUND(SUM(debit)::numeric, 2) = ROUND(SUM(credit)::numeric, 2)
                {$limitClause}
            ) as t
        SQL;

        $groupsCount = (int) DB::selectOne($countSql)->group_count;

        if ($groupsCount > 0) {
            $updateStoreFilter = $storeUid ? " AND general_ledger.store_uid = '" . $storeUid . "'" : '';

            $sql = <<<SQL
                UPDATE general_ledger 
                SET balance_reference_uid = sub.first_uid
                FROM (
                    SELECT reference_type, reference_uid,
                           MIN(uid::text)::uuid as first_uid
                    FROM general_ledger
                    WHERE balance_reference_uid IS NULL {$storeFilter}
                    GROUP BY reference_type, reference_uid
                    HAVING COUNT(*) >= 2 
                       AND ROUND(SUM(debit)::numeric, 2) = ROUND(SUM(credit)::numeric, 2)
                    {$limitClause}
                ) AS sub
                WHERE general_ledger.reference_type = sub.reference_type
                  AND general_ledger.balance_reference_uid IS NULL
                  AND (
                      general_ledger.reference_uid = sub.reference_uid
                      OR (general_ledger.reference_uid IS NULL AND sub.reference_uid IS NULL)
                  )
                  {$updateStoreFilter}
            SQL;

            DB::update($sql);
        }

        return $groupsCount;
    }

    // ponytail: create balancing entries to offset an unbalanced general_ledger row.
    // Accepts flat (single COA) or split (allocations array) mode via controller.
    // MULTISTORE: copy store_uid from original entry to new balancing rows
    // so they belong to the same store (DB::table insert bypasses BelongsToStore creating event).
    public function balanceEntry(string $unbalancedUid, array $allocations): array
    {
        $original = GeneralLedger::where('uid', $unbalancedUid)->lockForUpdate()->firstOrFail();

        if ($original->balance_reference_uid !== null) {
            throw new \RuntimeException('Entry sudah memiliki balance_reference_uid.');
        }

        $target = (string) ((float) $original->debit > 0 ? $original->debit : $original->credit);
        if (count($allocations) === 1 && !isset($allocations[0]['amount'])) {
            $allocations[0]['amount'] = $target;
        }

        $toCents = static fn ($amount): int => (int) round((float) $amount * 100);
        if (array_sum(array_map(fn ($allocation) => $toCents($allocation['amount'] ?? 0), $allocations)) !== $toCents($target)) {
            throw new \RuntimeException('Total alokasi harus sama dengan nominal entry unbalanced.');
        }

        $coaNames = ChartOfAccount::whereIn('uid', array_column($allocations, 'chart_of_account_uid'))->pluck('nama', 'uid');
        $now = now();
        $rows = array_map(function ($allocation) use ($original, $unbalancedUid, $coaNames, $now) {
            $uid = (string) Str::uuid();
            $amount = $allocation['amount'];

            return [
                'uid' => $uid,
                'chart_of_account_uid' => $allocation['chart_of_account_uid'],
                'transaction_coa_mapping_uid' => $original->transaction_coa_mapping_uid,
                'balance_reference_uid' => $unbalancedUid,
                'transaction_date' => $original->transaction_date,
                'debit' => (float) $original->credit > 0 ? $amount : 0,
                'credit' => (float) $original->debit > 0 ? $amount : 0,
                'reference_type' => $original->reference_type,
                'reference_uid' => $original->reference_uid,
                'description' => $coaNames[$allocation['chart_of_account_uid']],
                'store_uid' => $original->store_uid, // MULTISTORE: copy from original
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, $allocations);

        DB::table('general_ledger')->insert($rows);
        DB::table('general_ledger')->where('uid', $unbalancedUid)->update(['balance_reference_uid' => $unbalancedUid]);

        return [
            'original_uid' => $unbalancedUid,
            'balancing_uid' => $rows[0]['uid'],
            'balancing_uids' => array_column($rows, 'uid'),
            'debit' => array_sum(array_column($rows, 'debit')),
            'credit' => array_sum(array_column($rows, 'credit')),
        ];
    }
}
