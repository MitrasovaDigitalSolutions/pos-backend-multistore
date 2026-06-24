<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class CashAccount extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = [
        'nama',
        'tipe',
        'saldo',
    ];

    protected function casts(): array
    {
        return [
            'saldo' => 'integer',
        ];
    }
}
