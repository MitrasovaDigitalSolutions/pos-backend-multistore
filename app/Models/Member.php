<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Member extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'store_uid',
        'kode',
        'nama',
        'email',
        'nomor_telepon',
        'alamat',
        'tanggal_lahir',
        'jenis_kelamin',
        'poin',
        'hutang',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_lahir' => 'date',
            'poin' => 'integer',
            'hutang' => 'integer',
        ];
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function debtTransactions(): HasMany
    {
        return $this->hasMany(Sale::class)
            ->where('metode_pembayaran', 'debt')
            ->orderByDesc('created_at');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(MemberPayment::class, 'member_uid', 'uid')
            ->where('status', '!=', 'void')
            ->orderByDesc('tanggal_bayar');
    }

    public function allPayments(): HasMany
    {
        return $this->hasMany(MemberPayment::class, 'member_uid', 'uid')
            ->orderByDesc('tanggal_bayar');
    }
}
