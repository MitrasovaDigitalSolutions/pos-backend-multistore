<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'sale_items',
            'purchase_order_items',
            'stock_receiving_items',
            'purchase_return_items',
            'stock_opname_items',
            'cash_drawer_movements',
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
            'sale_items',
            'purchase_order_items',
            'stock_receiving_items',
            'purchase_return_items',
            'stock_opname_items',
            'cash_drawer_movements',
        ];

        foreach ($tables as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dropIndex(['store_uid']);
                $table->dropColumn('store_uid');
            });
        }
    }
};
