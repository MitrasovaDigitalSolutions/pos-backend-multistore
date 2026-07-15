<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'cash_accounts',
            'cash_ledger',
            'expenses',
            'expense_categories',
            'chart_of_accounts',
            'general_ledger',
            'manual_journals',
            'manual_journal_lines',
            'transaction_coa_mappings',
            'activity_logs',
        ];

        foreach ($tables as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->string('store_uid', 36)->nullable()->after('uid');
                $table->index('store_uid');
            });
        }
    }

    public function down(): void
    {
        $tables = [
            'cash_accounts',
            'cash_ledger',
            'expenses',
            'expense_categories',
            'chart_of_accounts',
            'general_ledger',
            'manual_journals',
            'manual_journal_lines',
            'transaction_coa_mappings',
            'activity_logs',
        ];

        foreach ($tables as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dropIndex(['store_uid']);
                $table->dropColumn('store_uid');
            });
        }
    }
};
