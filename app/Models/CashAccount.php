<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CashAccount extends Model
{
    use BelongsToStore, HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'nama',
        'tipe',
        'nomor_rekening',
        'deskripsi',
        'saldo',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'saldo' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}

