<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('user_uid')->nullable()->after('chart_of_account_uid');
            $table->foreign('user_uid')->references('uid')->on('users')->onDelete('set null');
            $table->index('user_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropIndex(['user_uid']);
            $table->dropForeign(['user_uid']);
            $table->dropColumn('user_uid');
        });
    }
};
