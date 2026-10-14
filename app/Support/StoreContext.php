<?php

namespace App\Support;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;

class StoreContext
{
    public function __construct(public readonly Store $store) {}

    public function store(): Store
    {
        return $this->store;
    }

    public static function current(): ?Store
    {
        return app()->bound(self::class) ? app(self::class)->store() : null;
    }

    public static function uid(): ?string
    {
        return app(self::class)->store()->uid;
    }

    public static function enabled(): bool
    {
        return filter_var(config('multistore.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Defense-in-depth: abort 403 if the given model does not belong to the
     * active store. No-op when multistore is disabled. Only call this on
     * models that carry a store_uid column (i.e. use BelongsToStore).
     */
    public static function assertOwns(Model $model): void
    {
        if (!self::enabled()) {
            return;
        }

        $uid = self::uid();

        if (empty($model->store_uid) || $model->store_uid !== $uid) {
            abort(403, 'Resource does not belong to the active store.');
        }
    }
}
