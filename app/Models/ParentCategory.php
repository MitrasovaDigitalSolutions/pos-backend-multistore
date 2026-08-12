<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Models\Concerns\BelongsToStore;

class ParentCategory extends Model
{
    use HasUuids;
    use BelongsToStore;

    protected $primaryKey = 'uid';
    protected $keyType = 'string';

    protected $fillable = [
        'nama',
    ];

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_parent_category', 'parent_category_uid', 'category_uid');
    }
}
