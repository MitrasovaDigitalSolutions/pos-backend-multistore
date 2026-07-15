<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::getConnection()->statement("UPDATE sale_items SET store_uid = (SELECT store_uid FROM sales WHERE sales.uid = sale_items.sale_uid) WHERE store_uid IS NULL");
        Schema::getConnection()->statement("UPDATE purchase_order_items SET store_uid = (SELECT store_uid FROM purchase_orders WHERE purchase_orders.uid = purchase_order_items.purchase_order_uid) WHERE store_uid IS NULL");
        Schema::getConnection()->statement("UPDATE stock_receiving_items SET store_uid = (SELECT store_uid FROM stock_receivings WHERE stock_receivings.uid = stock_receiving_items.stock_receiving_uid) WHERE store_uid IS NULL");
        Schema::getConnection()->statement("UPDATE purchase_return_items SET store_uid = (SELECT store_uid FROM purchase_returns WHERE purchase_returns.uid = purchase_return_items.purchase_return_uid) WHERE store_uid IS NULL");
        Schema::getConnection()->statement("UPDATE stock_opname_items SET store_uid = (SELECT store_uid FROM stock_opnames WHERE stock_opnames.uid = stock_opname_items.stock_opname_uid) WHERE store_uid IS NULL");
        Schema::getConnection()->statement("UPDATE cash_drawer_movements SET store_uid = (SELECT store_uid FROM cash_drawer_sessions WHERE cash_drawer_sessions.uid = cash_drawer_movements.cash_drawer_session_uid) WHERE store_uid IS NULL");

        $tables = [
            'cash_accounts', 'cash_ledger', 'expenses', 'expense_categories',
            'chart_of_accounts', 'general_ledger', 'manual_journals',
            'manual_journal_lines', 'transaction_coa_mappings', 'activity_logs',
            'app_settings', 'members', 'suppliers'
        ];

        foreach ($tables as $table) {
            Schema::getConnection()->statement("UPDATE {$table} SET store_uid = (SELECT uid FROM stores LIMIT 1) WHERE store_uid IS NULL");
        }

        Schema::getConnection()->statement("
            INSERT INTO product_stores (product_uid, store_uid, stok, harga_beli, harga_jual, harga_beli_avg, margin, status, created_at, updated_at)
            SELECT p.uid, (SELECT uid FROM stores LIMIT 1), COALESCE(p.stok, 0), COALESCE(p.harga_beli, 0), COALESCE(p.harga_jual, 0), p.harga_beli_avg, COALESCE(p.margin, 0), p.status, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM products p
            WHERE NOT EXISTS (SELECT 1 FROM product_stores ps WHERE ps.product_uid = p.uid AND ps.store_uid = (SELECT uid FROM stores LIMIT 1))
        ");
    }

    public function down(): void
    {
        $tables = [
            'sale_items', 'purchase_order_items', 'stock_receiving_items',
            'purchase_return_items', 'stock_opname_items', 'cash_drawer_movements',
            'cash_accounts', 'cash_ledger', 'expenses', 'expense_categories',
            'chart_of_accounts', 'general_ledger', 'manual_journals',
            'manual_journal_lines', 'transaction_coa_mappings', 'activity_logs',
            'app_settings', 'members', 'suppliers'
        ];

        foreach ($tables as $table) {
            Schema::getConnection()->statement("UPDATE {$table} SET store_uid = NULL");
        }

        Schema::getConnection()->statement("DELETE FROM product_stores");
    }
};
