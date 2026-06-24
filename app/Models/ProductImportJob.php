<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

use Illuminate\Database\Eloquent\Model;

class ProductImportJob extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';
    //
    protected $fillable = [
        'user_uid',
        'file_name',
        'total_rows',
        'processed_rows',
        'imported_rows',
        'skipped_rows',
        'status',
        'error_message',
    ];
}
