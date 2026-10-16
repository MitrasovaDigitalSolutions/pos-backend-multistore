<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('store_remittance_uid')->nullable()->after('consignment_payment_uid');
            $table->foreign('store_remittance_uid')->references('uid')->on('store_remittances')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropForeign(['store_remittance_uid']);
            $table->dropColumn('store_remittance_uid');
        });
    }
};
