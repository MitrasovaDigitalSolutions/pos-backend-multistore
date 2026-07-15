<?php

namespace App\Models\Concerns;

use App\Support\StoreContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;

trait BelongsToStore
{
    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', function (Builder $query) {
            if (App::bound(StoreContext::class) && StoreContext::enabled()) {
                $query->where(
                    $query->getModel()->getTable() . '.store_uid',
                    App::make(StoreContext::class)->uid()
                );
            }
        });

        static::creating(function (Model $model) {
            if (empty($model->store_uid) && App::bound(StoreContext::class) && StoreContext::enabled()) {
                $model->store_uid = App::make(StoreContext::class)->uid();
            }
        });
    }
}
