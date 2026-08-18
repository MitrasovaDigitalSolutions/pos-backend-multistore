<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * cash_ledger kehilangan index saat migrasi UUID (cash_account_id di-drop).
     * Query cash-flow: filter store_uid + orderBy created_at desc + paginate.
     * Index komposit (store_uid, created_at) & (cash_account_uid, created_at)
     * membuat filter+sort memakai index, bukan full scan.
     */
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->index(['store_uid', 'created_at'], 'cash_ledger_store_created_idx');
            $table->index(['cash_account_uid', 'created_at'], 'cash_ledger_account_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropIndex('cash_ledger_store_created_idx');
            $table->dropIndex('cash_ledger_account_created_idx');
        });
    }
};