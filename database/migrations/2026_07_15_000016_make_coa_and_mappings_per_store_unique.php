<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * COA codes and transaction COA mappings are per-store, so their
     * previously global unique constraints must become per-store.
     */
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropUnique('chart_of_accounts_kode_unique');
            $table->unique(['kode', 'store_uid']);
        });

        Schema::table('transaction_coa_mappings', function (Blueprint $table) {
            $table->dropUnique('transaction_coa_mappings_transaction_type_slot_unique');
            $table->unique(['transaction_type', 'slot', 'store_uid']);
        });
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropUnique(['kode', 'store_uid']);
            $table->unique('kode');
        });

        Schema::table('transaction_coa_mappings', function (Blueprint $table) {
            $table->dropUnique(['transaction_type', 'slot', 'store_uid']);
            $table->unique(['transaction_type', 'slot']);
        });
    }
};
