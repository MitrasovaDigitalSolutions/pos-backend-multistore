<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every resource table carries a logical `uid` primary key, but the
     * uuid migration added it as nullable without a unique index. Later
     * migrations create foreign keys referencing these `uid` columns, which
     * requires the parent key to be unique (enforced strictly by SQLite, and
     * required by PostgreSQL too). This makes the `uid` columns unique so the
     * foreign keys are valid. Guarded so it is a no-op where the index already
     * exists (e.g. production run from an earlier migration variant).
     */
    public function up(): void
    {
        $tables = [
            'users', 'categories', 'brands', 'suppliers', 'members', 'products',
            'activity_logs', 'cash_accounts', 'cash_drawer_sessions', 'cash_drawer_movements',
            'sales', 'sale_items', 'expenses', 'expense_categories', 'cash_ledger',
            'purchase_orders', 'purchase_order_items', 'stock_receivings', 'stock_receiving_items',
            'purchase_returns', 'purchase_return_items', 'purchase_return_settlements',
            'stock_movements', 'stock_opnames', 'stock_opname_items',
            'supplier_payments', 'supplier_credits', 'product_price_logs', 'product_import_jobs',
        ];

        foreach ($tables as $table) {
            if (!Schema::hasColumn($table, 'uid')) {
                continue;
            }
            $index = $table . '_uid_unique';
            if (Schema::hasIndex($table, $index)) {
                continue;
            }
            Schema::table($table, function (Blueprint $table) {
                $table->unique('uid');
            });
        }
    }

    public function down(): void
    {
        $tables = [
            'users', 'categories', 'brands', 'suppliers', 'members', 'products',
            'activity_logs', 'cash_accounts', 'cash_drawer_sessions', 'cash_drawer_movements',
            'sales', 'sale_items', 'expenses', 'expense_categories', 'cash_ledger',
            'purchase_orders', 'purchase_order_items', 'stock_receivings', 'stock_receiving_items',
            'purchase_returns', 'purchase_return_items', 'purchase_return_settlements',
            'stock_movements', 'stock_opnames', 'stock_opname_items',
            'supplier_payments', 'supplier_credits', 'product_price_logs', 'product_import_jobs',
        ];

        foreach ($tables as $table) {
            if (!Schema::hasColumn($table, 'uid')) {
                continue;
            }
            $index = $table . '_uid_unique';
            if (!Schema::hasIndex($table, $index)) {
                continue;
            }
            Schema::table($table, function (Blueprint $table) {
                $table->dropUnique('uid');
            });
        }
    }
};
