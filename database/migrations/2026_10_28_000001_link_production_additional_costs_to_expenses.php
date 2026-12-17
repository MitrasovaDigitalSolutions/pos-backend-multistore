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
        Schema::table('productions', function (Blueprint $table) {
            $table->uuid('cash_account_uid')->nullable()->after('store_uid');
            $table->foreign('cash_account_uid')
                ->references('uid')
                ->on('cash_accounts')
                ->nullOnDelete();
            $table->index('cash_account_uid');
        });

        Schema::table('production_additional_costs', function (Blueprint $table) {
            $table->uuid('expense_category_uid')->nullable()->after('production_uid');
            $table->uuid('expense_uid')->nullable()->after('expense_category_uid');

            $table->foreign('expense_category_uid')
                ->references('uid')
                ->on('expense_categories')
                ->nullOnDelete();
            $table->foreign('expense_uid')
                ->references('uid')
                ->on('expenses')
                ->nullOnDelete();

            $table->index('expense_category_uid');
            $table->index('expense_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_additional_costs', function (Blueprint $table) {
            $table->dropForeign(['expense_category_uid']);
            $table->dropForeign(['expense_uid']);
            $table->dropIndex(['expense_category_uid']);
            $table->dropIndex(['expense_uid']);
            $table->dropColumn(['expense_category_uid', 'expense_uid']);
        });

        Schema::table('productions', function (Blueprint $table) {
            $table->dropForeign(['cash_account_uid']);
            $table->dropIndex(['cash_account_uid']);
            $table->dropColumn('cash_account_uid');
        });
    }
};
