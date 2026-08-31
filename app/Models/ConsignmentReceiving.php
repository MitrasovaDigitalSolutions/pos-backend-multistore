<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConsignmentReceiving extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';

    use HasFactory;

    protected $fillable = [
        'store_uid',
        'user_uid',
        'nomor_konsinyasi',
        'supplier_uid',
        'supplier',
        'tanggal_terima',
        'tanggal_jatuh_tempo',
        'catatan',
        'status',
        'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'user_uid' => 'string',
            'supplier_uid' => 'string',
            'tanggal_terima' => 'date',
            'tanggal_jatuh_tempo' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    protected $appends = ['sisa_hutang', 'is_overdue'];

    /**
     * Sisa hutang konsinyasi = nilai barang yang sudah laku (qty_terjual x harga_beli)
     * dikurangi total pembayaran (non-void). Floor di 0.
     */
    public function getSisaHutangAttribute(): int
    {
        $terjual = (int) $this->items()
            ->selectRaw('COALESCE(SUM(qty_terjual * harga_beli), 0) as total')
            ->value('total');

        $dibayar = (int) $this->payments()->where('status', '!=', 'void')->sum('jumlah_bayar');

        return max(0, $terjual - $dibayar);
    }

    /**
     * Sisa barang titipan yang belum terjual/diretur.
     */
    public function getSisaTitipanAttribute(): float
    {
        $this->loadMissing('items');

        return (float) $this->items->sum(fn ($i) => max(0, $i->kuantitas - $i->qty_terjual - $i->qty_diretur));
    }

    /**
     * Terlambat bayar: jatuh tempo sudah lewat dan masih ada sisa hutang.
     * Dihitung saat serialisasi, bukan kolom tersimpan.
     */
    public function getIsOverdueAttribute(): bool
    {
        return $this->tanggal_jatuh_tempo !== null
            && $this->tanggal_jatuh_tempo->isPast()
            && ! $this->tanggal_jatuh_tempo->isToday()
            && $this->sisa_hutang > 0;
    }

    public function items(): HasMany
    {
        return $this->hasMany(ConsignmentReceivingItem::class, 'consignment_receiving_uid', 'uid');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ConsignmentPayment::class, 'consignment_receiving_uid', 'uid');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uid', 'uid');
    }

    public function supplier_relationship(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_uid', 'uid');
    }
}
