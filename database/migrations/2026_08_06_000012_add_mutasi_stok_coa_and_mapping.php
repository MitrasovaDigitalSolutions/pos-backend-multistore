<?php

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CoA 1-1350 "Mutasi Stok Antartoko" + stock_movement slot movement_intransit,
     * seeded per existing store (plus the legacy global row) so stock transfers
     * can post in-transit GL entries.
     */
    public function up(): void
    {
        $storeUids = DB::table('chart_of_accounts')->distinct()->pluck('store_uid');

        foreach ($storeUids as $storeUid) {
            // ponytail: store_uid is not fillable on these models — firstOrCreate would
            // silently drop it, so stamp it explicitly after create like the seeders do.
            $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                ['kode' => '1-1350', 'store_uid' => $storeUid],
                ['nama' => 'Mutasi Stok Antartoko', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null]
            );
            $coa->store_uid = $storeUid;
            $coa->saveQuietly();

            $mapping = TransactionCoaMapping::withoutGlobalScopes()->firstOrCreate(
                ['transaction_type' => 'stock_movement', 'slot' => 'movement_intransit', 'store_uid' => $storeUid],
                ['chart_of_account_uid' => $coa->uid]
            );
            $mapping->store_uid = $storeUid;
            $mapping->saveQuietly();
        }
    }

    public function down(): void
    {
        TransactionCoaMapping::where('transaction_type', 'stock_movement')
            ->where('slot', 'movement_intransit')
            ->delete();

        ChartOfAccount::where('kode', '1-1350')->delete();
    }
};
