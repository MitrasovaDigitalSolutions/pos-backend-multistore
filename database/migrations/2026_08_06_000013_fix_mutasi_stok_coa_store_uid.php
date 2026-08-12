<?php

use App\Models\ChartOfAccount;
use App\Models\Store;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Fix for 2026_08_06_000012: store_uid is NOT fillable on ChartOfAccount /
     * TransactionCoaMapping, so firstOrCreate silently stamped NULL store_uid.
     * Remove the broken global rows and create one proper 1-1350 +
     * movement_intransit mapping per store (stamped explicitly, like the seeders).
     */
    public function up(): void
    {
        TransactionCoaMapping::withoutGlobalScopes()
            ->where('transaction_type', 'stock_movement')
            ->where('slot', 'movement_intransit')
            ->whereNull('store_uid')
            ->delete();

        ChartOfAccount::withoutGlobalScopes()
            ->where('kode', '1-1350')
            ->whereNull('store_uid')
            ->delete();

        foreach (Store::all() as $store) {
            $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                ['kode' => '1-1350', 'store_uid' => $store->uid],
                ['nama' => 'Mutasi Stok Antartoko', 'tipe' => 'asset', 'saldo_normal' => 'debit', 'parent_uid' => null]
            );
            $coa->store_uid = $store->uid;
            $coa->saveQuietly();

            $mapping = TransactionCoaMapping::withoutGlobalScopes()->firstOrCreate(
                ['transaction_type' => 'stock_movement', 'slot' => 'movement_intransit', 'store_uid' => $store->uid],
                ['chart_of_account_uid' => $coa->uid]
            );
            $mapping->store_uid = $store->uid;
            $mapping->saveQuietly();
        }
    }

    public function down(): void
    {
        // no-op: 000012's down() already removes the 1-1350 rows.
    }
};
