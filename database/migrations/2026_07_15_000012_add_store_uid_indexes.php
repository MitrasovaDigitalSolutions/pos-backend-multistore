<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'users', 'categories', 'brands', 'suppliers', 'members', 'sales',
            'cash_drawer_sessions', 'purchase_orders', 'purchase_returns',
            'purchase_return_settlements', 'stock_movements', 'stock_receivings',
            'stock_opnames', 'supplier_payments', 'supplier_credits', 'member_payments'
        ];

        foreach ($tables as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->index('store_uid');
            });
        }
    }

    public function down(): void
    {
        $tables = [
            'users', 'categories', 'brands', 'suppliers', 'members', 'sales',
            'cash_drawer_sessions', 'purchase_orders', 'purchase_returns',
            'purchase_return_settlements', 'stock_movements', 'stock_receivings',
            'stock_opnames', 'supplier_payments', 'supplier_credits', 'member_payments'
        ];

        foreach ($tables as $table_name) {
            Schema::table($table_name, function (Blueprint $table) {
                $table->dropIndex(['store_uid']);
            });
        }
    }
};
