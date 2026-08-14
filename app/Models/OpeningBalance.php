<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OpeningBalance extends Model
{
    protected $fillable = [
        'store_uid',
        'chart_of_account_uid',
        'debit',
        'credit',
    ];

    protected $casts = [
        'debit' => 'integer',
        'credit' => 'integer',
    ];
}
