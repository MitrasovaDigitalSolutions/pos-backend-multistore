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
        Schema::table('expense_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('expense_categories', 'chart_of_account_uid')) {
                $table->uuid('chart_of_account_uid')->nullable();
                $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->nullOnDelete();
                $table->index('chart_of_account_uid');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            if (Schema::hasColumn('expense_categories', 'chart_of_account_uid')) {
                $table->dropForeign(['chart_of_account_uid']);
                $table->dropIndex(['chart_of_account_uid']);
                $table->dropColumn('chart_of_account_uid');
            }
        });
    }
};
