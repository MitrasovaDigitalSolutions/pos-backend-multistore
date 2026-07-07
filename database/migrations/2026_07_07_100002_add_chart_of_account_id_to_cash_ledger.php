<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('chart_of_account_uid')->nullable();
            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropForeign(['chart_of_account_uid']);
            $table->dropColumn('chart_of_account_uid');
        });
    }
};