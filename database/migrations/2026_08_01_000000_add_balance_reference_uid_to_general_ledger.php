<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->uuid('balance_reference_uid')->nullable()->after('transaction_coa_mapping_uid');
        });
    }

    public function down(): void
    {
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->dropColumn('balance_reference_uid');
        });
    }
};
