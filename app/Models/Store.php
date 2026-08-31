<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Store extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['uid', 'nama', 'alamat', 'telepon', 'is_active', 'is_central'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_stores', 'store_uid', 'user_uid');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_stores', 'store_uid', 'product_uid');
    }
}
