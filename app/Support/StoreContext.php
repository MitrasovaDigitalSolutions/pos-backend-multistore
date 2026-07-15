<?php

namespace App\Support;

use App\Models\Store;

class StoreContext
{
    public function __construct(public readonly Store $store) {}

    public function store(): Store
    {
        return $this->store;
    }

    public function uid(): string
    {
        return $this->store->uid;
    }

    public static function enabled(): bool
    {
        return filter_var(config('multistore.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }
}
