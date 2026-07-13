<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ponytail: operational GL rows reference their TransactionCoaMapping row (by uid) so the
        // current CoA is resolved at read time. No DB-level FK: if a mapping is deleted the row keeps
        // its stored chart_of_account_uid as a fallback (resolved in PHP).
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->uuid('transaction_coa_mapping_uid')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->dropColumn('transaction_coa_mapping_uid');
        });
    }
};
