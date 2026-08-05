<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_category_uid', 'uid');
    }
}
