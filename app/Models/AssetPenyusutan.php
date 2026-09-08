<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class AssetPenyusutan extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'store_uid',
        'nomor_transaksi',
        'asset_uid',
        'tanggal',
        'nominal',
        'nilai_buku_sebelum',
        'nilai_buku_sesudah',
        'keterangan',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'nominal' => 'integer',
            'nilai_buku_sebelum' => 'integer',
            'nilai_buku_sesudah' => 'integer',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_uid', 'uid');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'uid');
    }

    protected static function booted(): void
    {
        static::creating(function (AssetPenyusutan $pys) {
            if (empty($pys->nomor_transaksi)) {
                $datePrefix = Carbon::parse($pys->tanggal)->format('Ym');
                $prefix = 'SUSUT-' . $datePrefix . '-';

                $maxSeq = static::withoutGlobalScopes()
                    ->where('nomor_transaksi', 'LIKE', $prefix . '%')
                    ->get(['nomor_transaksi'])
                    ->map(function ($item) use ($prefix) {
                        if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $item->nomor_transaksi, $matches)) {
                            return (int) $matches[1];
                        }
                        return 0;
                    })
                    ->max() ?? 0;

                $seq = $maxSeq + 1;
                $guard = 0;

                do {
                    $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                    $exists = static::withoutGlobalScopes()->where('nomor_transaksi', $candidate)->exists();
                    if ($exists) {
                        $seq++;
                    }
                    $guard++;
                } while ($exists && $guard < 1000);

                $pys->nomor_transaksi = $candidate;
            }

            if (empty($pys->created_by) && auth('sanctum')->check()) {
                $pys->created_by = auth('sanctum')->id();
            }
        });
    }
}
