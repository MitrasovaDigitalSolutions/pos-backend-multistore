<?php

namespace App\Domain\Sales\Extensions;

use App\Models\Sale;
use App\Models\User;

/**
 * Pharmacy sale extension stub.
 * Ready to be expanded with FEFO batch deduction, prescription fees (tuslah), and compounded formulas.
 */
class PharmacySaleExtension extends RetailSaleExtension
{
    /**
     * Deduct inventory stock for sale items.
     *
     * shortcut: FEFO batch allocation and compounded medicine ingredient deduction to be implemented in Phase 4.
     */
    public function deductStock(Sale $sale, User $cashier): void
    {
        // Currently delegates to standard product stock deduction until Phase 4 (Pharmacy module) is activated.
        parent::deductStock($sale, $cashier);
    }

    /**
     * Optional domain hook executed after transaction record and payment are saved.
     */
    public function afterSaleCompleted(Sale $sale, array $payload): void
    {
        // shortcut: Record prescription history and compounded medicine records in Phase 4.
        parent::afterSaleCompleted($sale, $payload);
    }
}
