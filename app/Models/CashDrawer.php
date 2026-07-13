<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashDrawer extends Model
{
    use HasUuids, HasFactory;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'store_uid',
        'nama',
        'saldo',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'store_uid' => 'string',
            'saldo' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(CashDrawerSession::class, 'cash_drawer_uid', 'uid');
    }
}
