<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Category extends Model
{
    use HasUuids;

    protected $primaryKey = 'uid';

    protected $fillable = ['nama', 'parent_category_uid'];

    public function parentCategory(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ParentCategory::class, 'parent_category_uid', 'uid');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_uid', 'uid');
    }
}

