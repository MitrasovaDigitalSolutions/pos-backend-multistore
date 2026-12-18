<?php

namespace App\Observers;

use App\Models\ProductPriceLog;
use App\Models\ProductStore;

class ProductStoreObserver
{
    /**
     * Record per-store price/HPP updates into product_price_logs when multistore is enabled.
     */
    public function updated(ProductStore $productStore): void
    {
        ProductPriceLog::recordObservedChange(
            $productStore,
            (string) $productStore->product_uid,
            $productStore->store_uid ? (string) $productStore->store_uid : null
        );
    }
}
