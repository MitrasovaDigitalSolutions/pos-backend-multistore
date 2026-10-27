<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\CashDrawerMovement;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Sale extends Model
{
    use BelongsToStore;
    use HasFactory, HasUuids;

    public ?array $prescriptions_payload = null;

    protected $primaryKey = 'uid';

    protected $appends = ['cash_received', 'tanggal_transaksi', 'compounded_items', 'prescriptions'];

    protected $fillable = [
        'uid',
        'store_uid',
        'user_uid',
        'member_uid',
        'cash_drawer_session_uid',
        'nomor_transaksi',
        'nama_transaksi',
        'subtotal',
        'pajak',
        'diskon',
        'diskon_grosir',
        'total',
        'metode_pembayaran',
        'nominal_bayar',
        'kembalian',
        'cash_amount',
        'card_amount',
        'jenis_kartu',
        'nomor_kartu_akhir',
        'referensi_edc',
        'status',
        'catatan_void',
        'voided_at',
        'void_by_uid',
        'is_offline',
        'offline_id',
        'synced_at',
        'debt_amount'
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'pajak' => 'integer',
            'diskon' => 'integer',
            'diskon_grosir' => 'integer',
            'total' => 'integer',
            'nominal_bayar' => 'integer',
            'kembalian' => 'integer',
            'cash_amount' => 'integer',
            'card_amount' => 'integer',
            'debt_amount' => 'integer',
            'member_uid' => 'string',
            'cash_drawer_session_uid' => 'string',
            'user_uid' => 'string',
            'is_offline' => 'boolean',
            'voided_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted()
    {
        // Remove created observer completely since sale is created as draft

        static::updated(function (Sale $sale) {
            $oldStatus = $sale->getOriginal('status');
            $newStatus = $sale->status;

            // When a sale transitions from draft to completed
            if ($oldStatus === 'draft' && $newStatus === 'completed') {
                // Handle Cash Portion (Kas Kasir)
                $cashAmount = (int) $sale->cash_amount;
                if ($cashAmount > 0) {
                    CashLedger::create([
                        'cash_account_uid' => AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID),
                        'amount' => $cashAmount,
                        'tipe' => 'inflow',
                        'kategori' => 'sales',
                        'sale_uid' => $sale->uid,
                        'cash_drawer_session_uid' => $sale->cash_drawer_session_uid,
                    ]);
                }

                // Handle Card Portion (Saldo Bank)
                $cardAmount = (int) $sale->card_amount;
                if ($cardAmount > 0) {
                    CashLedger::create([
                        'cash_account_uid' => AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_BANK_UID),
                        'amount' => $cardAmount,
                        'tipe' => 'inflow',
                        'kategori' => 'sales',
                        'sale_uid' => $sale->uid,
                        // Card payments do NOT go into the physical cash drawer session
                    ]);
                }
            }

            // When a sale is voided
            if ($oldStatus !== 'void' && $newStatus === 'void') {
                // Create reversal entries instead of deleting
                $originalSession = CashDrawerSession::withoutGlobalScopes()->find($sale->cash_drawer_session_uid);
                
                CashLedger::withoutGlobalScopes()->where('sale_uid', $sale->uid)->get()->each(function ($ledger) use ($sale, $originalSession) {
                    $isPhysicalCash = $ledger->cash_account_uid === AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_REGISTER_UID);
                    $targetAccountUid = $ledger->cash_account_uid;
                    
                    if ($isPhysicalCash && $originalSession && $originalSession->status === 'closed') {
                        $targetAccountUid = AppSetting::resolveCashAccountUid(AppSetting::CASH_ACCOUNT_MAIN_UID);
                    }
                    
                    CashLedger::create([
                        'cash_account_uid' => $targetAccountUid,
                        'amount' => -$ledger->amount,
                        'tipe' => $ledger->tipe === 'inflow' ? 'outflow' : 'inflow',
                        'kategori' => 'sale_void',
                        'sale_uid' => $ledger->sale_uid,
                        'cash_drawer_session_uid' => $ledger->cash_drawer_session_uid,
                        'created_at' => $sale->voided_at, // Use the time the transaction was voided
                        'updated_at' => $sale->voided_at,
                    ]);
                });

                // Restore stock for each non-service item with a compensating movement.
                $sale->loadMissing('items.product');
                foreach ($sale->items as $item) {
                    $product = $item->product;
                    if (!$product || $product->is_jasa) {
                        continue;
                    }
                    $rec = $product->stockPriceRecord($sale->store_uid);
                    $stokSebelum = (float) $rec->stok;
                    $rec->increment('stok', $item->kuantitas);

                    StockMovement::create([
                        'store_uid' => $sale->store_uid,
                        'product_uid' => $product->uid,
                        'tipe' => 'sale_void',
                        'kuantitas' => $item->kuantitas,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSebelum + $item->kuantitas,
                        'referensi_uid' => $sale->uid,
                        'referensi_tipe' => 'sale',
                        'alasan' => 'Pembatalan transaksi ' . $sale->nomor_transaksi,
                        'user_uid' => $sale->void_by_uid ?? $sale->user_uid,
                    ]);

                    // Balik alokasi konsinyasi: kembalikan qty_terjual ke sesi.
                    // ponytail: hanya item yang FK sesi-nya terisi; non-konsinyasi skip.
                    if ($item->consignment_receiving_item_uid) {
                        \App\Models\ConsignmentReceivingItem::withoutGlobalScopes()
                            ->where('uid', $item->consignment_receiving_item_uid)
                            ->decrement('qty_terjual', $item->kuantitas);
                    }
                }
                
                // Handle Member debt
                if ($sale->member_uid && $sale->debt_amount > 0) {
                    $member = Member::withoutGlobalScopes()->where('uid', $sale->member_uid)->first();
                    if ($member) {
                        $member->decrement('hutang', $sale->debt_amount);
                    }
                }
                
                // Handle CashDrawer
                $cashPayment = (int) $sale->cash_amount;
                if ($cashPayment > 0 && $originalSession && $originalSession->status === 'open') {
                    // ponytail: use the original session directly — it's already open per the guard above.
                    // A separate lookup by user_uid+store_uid would miss sessions with non-standard store_uid.
                    CashDrawerMovement::create([
                        'cash_drawer_session_uid' => $originalSession->uid,
                        'type' => 'cash_out',
                        'amount' => $cashPayment,
                        'balance_before' => $originalSession->expected_cash,
                        'balance_after' => $originalSession->expected_cash - $cashPayment,
                        'note' => 'Pembatalan transaksi ' . $sale->nomor_transaksi,
                        'user_uid' => $sale->void_by_uid ?? $sale->user_uid,
                    ]);
                    $originalSession->decrement('expected_cash', $cashPayment);
                    $originalSession->decrement('cash_sales_total', $cashPayment);
                }
            }
        });

        static::deleted(function (Sale $sale) {
            // Delete per-row so CashAccount.saldo is reversed via the CashLedger event.
            // When sale deleted, keep deleting ledgers? Or reverse?
            // Usually we shouldn't delete sales, just void them. But if deleted, we leave the delete logic.
            CashLedger::where('sale_uid', $sale->uid)->get()->each->delete();
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function cashDrawerSession(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class, 'cash_drawer_session_uid', 'uid');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_uid', 'uid');
    }

    public function voidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'void_by_uid', 'uid');
    }

    public function getCashReceivedAttribute(): int
    {
        return (int) ($this->cash_amount ?? 0);
    }

    public function getTanggalTransaksiAttribute(): ?string
    {
        return $this->created_at?->toIso8601String() ?? $this->created_at?->toDateTimeString();
    }

    public function prescriptionHistories(): HasMany
    {
        return $this->hasMany(PrescriptionHistory::class, 'sale_uid', 'uid');
    }

    public function getCompoundedItemsAttribute()
    {
        return $this->relationLoaded('prescriptionHistories')
            ? $this->prescriptionHistories
            : null;
    }

    public function getPrescriptionsAttribute()
    {
        return $this->relationLoaded('prescriptionHistories')
            ? $this->prescriptionHistories
            : null;
    }
}

