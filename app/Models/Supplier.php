<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';
    use HasFactory;
    use BelongsToStore;

    protected $fillable = [
        'store_uid',
        'nama',
        'email',
        'nomor_telepon',
        'alamat',
    ];

    public function stockReceivings(): HasMany
    {
        return $this->hasMany(StockReceiving::class, 'supplier_uid', 'uid');
    }
}

