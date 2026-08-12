<?php

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CoA 2-1150 "Hutang Konsinyasi" + consignment COA mapping slots,
     * seeded per existing store (plus the legacy global row) so consignment
     * sales can post liability GL entries.
     */
    public function up(): void
    {
        $storeUids = DB::table('chart_of_accounts')->distinct()->pluck('store_uid');

        $coa = null;
        foreach ($storeUids as $storeUid) {
            // ponytail: store_uid is not fillable on these models — firstOrCreate would
            // silently drop it, so stamp it explicitly after create like the seeders do.
            $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                ['kode' => '2-1150', 'store_uid' => $storeUid],
                ['nama' => 'Hutang Konsinyasi', 'tipe' => 'liability', 'saldo_normal' => 'kredit', 'parent_uid' => null]
            );
            $coa->store_uid = $storeUid;
            $coa->saveQuietly();

            $slots = [
                ['consignment', 'sale_consignment_ap', '2-1150'],
                ['consignment_payment', 'consignment_payment_ap', '2-1150'],
                ['consignment_payment', 'consignment_payment_cash', '1-1000'],
                ['consignment_payment', 'consignment_payment_bank', '1-1100'],
            ];

            foreach ($slots as [$type, $slot, $kode]) {
                $slotCoa = $kode === '2-1150'
                    ? $coa
                    : ChartOfAccount::withoutGlobalScopes()->where('kode', $kode)->where('store_uid', $storeUid)->first();

                if (!$slotCoa) {
                    continue;
                }

                $mapping = TransactionCoaMapping::withoutGlobalScopes()->firstOrCreate(
                    ['transaction_type' => $type, 'slot' => $slot, 'store_uid' => $storeUid],
                    ['chart_of_account_uid' => $slotCoa->uid]
                );
                $mapping->store_uid = $storeUid;
                $mapping->saveQuietly();
            }
        }
    }

    public function down(): void
    {
        TransactionCoaMapping::whereIn('slot', ['sale_consignment_ap', 'consignment_payment_ap', 'consignment_payment_cash', 'consignment_payment_bank'])->delete();

        ChartOfAccount::where('kode', '2-1150')->delete();
    }
};
