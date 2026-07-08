<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('member_payment_uid')->nullable()->after('supplier_payment_uid');
            $table->foreign('member_payment_uid')->references('uid')->on('member_payments')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropForeign(['member_payment_uid']);
            $table->dropColumn('member_payment_uid');
        });
    }
};
