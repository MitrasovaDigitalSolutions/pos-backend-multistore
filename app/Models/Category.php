<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Category extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = ['nama', 'store_uid'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_uid', 'uid');
    }
}
