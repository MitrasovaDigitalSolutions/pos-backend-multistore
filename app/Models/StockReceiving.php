<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockReceiving extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;

    protected $fillable = [
        'store_uid',
        'purchase_order_uid',
        'nomor_penerimaan',
        'supplier',
        'supplier_uid',
        'nomor_faktur',
        'tanggal_terima',
        'catatan',
        'user_uid',
        'status',
        'nilai_faktur',
        'status_pembayaran',
        'metode_transaksi',
        'cash_account_uid',
        'nominal_bayar',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'purchase_order_uid' => 'string',
            'supplier_uid' => 'string',
            'user_uid' => 'string',
            'nilai_faktur' => 'integer',
            'nominal_bayar' => 'integer',
            'tanggal_terima' => 'datetime',
            'cash_account_uid' => 'string',
        ];
    }

    protected $appends = ['sisa_hutang'];

    public function getSisaHutangAttribute(): int
    {
        $totalPaid = $this->payments()->where('status', '!=', 'void')->sum('jumlah_bayar');
        $totalReturns = $this->purchaseReturns()->where('status', 'completed')->sum('total_nominal');
        
        $receivingUid = $this->uid;
        $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receivingUid) {
            $q->where('stock_receiving_uid', $receivingUid);
        })
            ->where('resolution_type', 'refund')
            ->where('status', '!=', 'void')
            ->sum('amount');

        return (int) max(0, ($this->nilai_faktur ?? 0) - $totalReturns - $totalPaid + $totalRefunds);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockReceivingItem::class, 'stock_receiving_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function supplier_relationship(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uid', 'uid');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_uid', 'uid');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'stock_receiving_uid');
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class, 'stock_receiving_uid', 'uid');
    }

    public function creditSettlements(): HasMany
    {
        return $this->hasMany(PurchaseReturnSettlement::class, 'target_receiving_uid');
    }
}

