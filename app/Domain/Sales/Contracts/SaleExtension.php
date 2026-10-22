<?php

namespace App\Domain\Sales\Contracts;

use App\Models\Sale;
use App\Models\User;

interface SaleExtension
{
    /**
     * Validate item stock availability before deduction.
     */
    public function validateStock(Sale $sale): void;

    /**
     * Deduct inventory stock for sale items and record stock movement audit logs.
     */
    public function deductStock(Sale $sale, User $cashier): void;

    /**
     * Optional domain hook executed after transaction record and payment are saved.
     */
    public function afterSaleCompleted(Sale $sale, array $payload): void;
}
