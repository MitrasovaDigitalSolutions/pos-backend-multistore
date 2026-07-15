<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Relations\HasMany;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Category extends Model
{
    use BelongsToStore;
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = ['nama', 'store_uid'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_uid', 'uid');
    }
}

