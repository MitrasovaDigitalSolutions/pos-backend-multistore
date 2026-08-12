<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('consignment_payment_uid')->nullable()->after('supplier_payment_uid');
            $table->index('consignment_payment_uid');
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropIndex(['consignment_payment_uid']);
            $table->dropColumn('consignment_payment_uid');
        });
    }
};
