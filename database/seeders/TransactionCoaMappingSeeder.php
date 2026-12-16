<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Seeder;

class TransactionCoaMappingSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [
            ['sale', 'sale_cash', '1-1100'],
            ['sale', 'sale_card', '1-1200'],
            ['sale', 'sale_receivable', '1-1300'],
            ['sale', 'sale_revenue', '4-1100'],
            ['sale', 'sale_residual', '4-1200'],
            ['sale', 'sale_vat', '2-1200'],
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
            ['member_payment', 'memberpayment_cash', '1-1100'],
            ['member_payment', 'memberpayment_bank', '1-1200'],
            ['purchase_return', 'return_ap', '2-1100'],
            ['purchase_return', 'return_inventory', '1-1400'],
            ['purchase_return', 'return_cash', '1-1100'],
            ['purchase_return', 'return_bank', '1-1200'],
            ['cash_ledger', 'cashledger_cash', '1-1100'],
            ['cash_ledger', 'cashledger_bank', '1-1200'],
            ['cash_ledger', 'cashledger_shortage', '5-6100'],
            ['cash_ledger', 'cashledger_overage', '4-2300'],
            ['stock_movement', 'movement_inventory', '1-1400'],
            ['stock_movement', 'movement_surplus', '4-2200'],
            ['stock_movement', 'movement_loss', '5-1300'],
            ['stock_movement', 'movement_intransit', '1-1350'],
            ['production', 'production_inventory', '1-1400'],
            ['production', 'production_rounding_gain', '4-2400'],
            ['production', 'production_rounding_loss', '5-6400'],
            ['production', 'production_reject_loss', '5-6500'],
            ['consignment', 'sale_consignment_ap', '2-1150'],
            ['consignment_payment', 'consignment_payment_ap', '2-1150'],
            ['consignment_payment', 'consignment_payment_cash', '1-1100'],
            ['consignment_payment', 'consignment_payment_bank', '1-1200'],
            ['sale', 'sale_internal_consignment_payable', '2-1180'],
            ['sale', 'sale_internal_consignment_fee', '4-1300'],
            ['store_remittance', 'remittance_payable', '2-1180'],
            ['store_remittance', 'remittance_cash', '1-1100'],
            ['store_remittance', 'remittance_bank', '1-1200'],
            ['store_remittance', 'remittance_central_revenue', '4-1100'],
            ['equity', 'shu_prior_years', '3-3200'],
        ];

        foreach ($rows as [$type, $slot, $kode]) {
            $coa = ChartOfAccount::where('kode', $kode)->first();
            if (!$coa) {
                continue;
            }
            TransactionCoaMapping::updateOrCreate(
                ['transaction_type' => $type, 'slot' => $slot],
                ['chart_of_account_uid' => $coa->uid],
            );
        }
    }
}
