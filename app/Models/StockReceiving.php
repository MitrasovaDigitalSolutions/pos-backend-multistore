<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockReceiving extends Model
{
    use HasFactory;

    protected $fillable = [
        'store_id',
        'purchase_order_id',
        'nomor_penerimaan',
        'supplier',
        'supplier_id',
        'nomor_faktur',
        'tanggal_terima',
        'catatan',
        'user_id',
        'status',
        'nilai_faktur',
        'status_pembayaran',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'purchase_order_id' => 'integer',
            'supplier_id' => 'integer',
            'user_id' => 'integer',
            'nilai_faktur' => 'integer',
            'tanggal_terima' => 'date',
        ];
    }

    protected $appends = ['sisa_hutang'];

    public function getSisaHutangAttribute(): int
    {
        $totalPaid = $this->payments()->where('status', '!=', 'void')->sum('jumlah_bayar');
        $totalReturns = $this->purchaseReturns()->where('status', 'completed')->sum('total_nominal');
        
        $receivingId = $this->id;
        $totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receivingId) {
            $q->where('stock_receiving_id', $receivingId);
        })
            ->where('resolution_type', 'refund')
            ->where('status', '!=', 'void')
            ->sum('amount');

        return (int) max(0, ($this->nilai_faktur ?? 0) - $totalReturns - $totalPaid + $totalRefunds);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockReceivingItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supplier_relationship(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class, 'stock_receiving_id');
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function creditSettlements(): HasMany
    {
        return $this->hasMany(PurchaseReturnSettlement::class, 'target_receiving_id');
    }
}
