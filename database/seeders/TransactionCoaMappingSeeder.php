<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use App\Support\StoreContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\App;

class TransactionCoaMappingSeeder extends Seeder
{
    // ponytail: seed the current hardcoded CoA choices so behavior is unchanged
    // until the user remaps. Idempotent via updateOrCreate on (type, slot).
    public function run(): void
    {
        // ponytail: WithoutModelEvents disables the BelongsToStore creating
        // stamp during seeding, so stamp store_uid explicitly when bound.
        $storeUid = App::bound(StoreContext::class) ? App::make(StoreContext::class)->uid() : null;

        $rows = [
            ['sale', 'sale_cash', '1-1100'],
            ['sale', 'sale_card', '1-1200'],
            ['sale', 'sale_receivable', '1-1300'],
            ['sale', 'sale_revenue', '4-1100'],
            ['sale', 'sale_residual', '4-1300'],
            ['sale', 'sale_vat', '2-1300'],
            ['sale', 'sale_cogs', '5-1100'],
            ['sale', 'sale_inventory', '1-1400'],
            ['stock_receiving', 'receiving_inventory', '1-1400'],
            ['stock_receiving', 'receiving_ap', '2-1100'],
            ['supplier_payment', 'payment_ap', '2-1100'],
            ['supplier_payment', 'payment_cash', '1-1100'],
            ['supplier_payment', 'payment_bank', '1-1200'],
            ['expense', 'expense_account', '5-3100'],
            ['expense', 'expense_cash', '1-1100'],
            ['expense', 'expense_bank', '1-1200'],
            ['member_payment', 'memberpayment_receivable', '1-1300'],
            ['purchase_return', 'return_ap', '2-1100'],
            ['purchase_return', 'return_inventory', '1-1400'],
            ['cash_ledger', 'cashledger_cash', '1-1100'],
            ['cash_ledger', 'cashledger_bank', '1-1200'],
            ['cash_ledger', 'cashledger_shortage', '5-9200'],
            ['cash_ledger', 'cashledger_overage', '4-2300'],
            ['stock_movement', 'movement_inventory', '1-1400'],
            ['stock_movement', 'movement_surplus', '4-2200'],
            ['stock_movement', 'movement_loss', '5-1300'],
            ['stock_movement', 'movement_intransit', '1-1350'],
            ['production', 'production_inventory', '1-1300'],
            ['consignment', 'sale_consignment_ap', '2-1150'],
            ['consignment_payment', 'consignment_payment_ap', '2-1150'],
            ['consignment_payment', 'consignment_payment_cash', '1-1000'],
            ['consignment_payment', 'consignment_payment_bank', '1-1100'],
            ['equity', 'shu_prior_years', '3-1200'],
        ];

        foreach ($rows as [$type, $slot, $kode]) {
            $coa = ChartOfAccount::where('kode', $kode)->first();
            if (!$coa) {
                continue;
            }
            $search = ['transaction_type' => $type, 'slot' => $slot];
            if ($storeUid !== null) {
                $search['store_uid'] = $storeUid;
            }
            $mapping = TransactionCoaMapping::updateOrCreate(
                $search,
                ['chart_of_account_uid' => $coa->uid],
            );

            if ($storeUid !== null && $mapping->store_uid !== $storeUid) {
                $mapping->store_uid = $storeUid;
                $mapping->saveQuietly();
            }
        }
    }
}
