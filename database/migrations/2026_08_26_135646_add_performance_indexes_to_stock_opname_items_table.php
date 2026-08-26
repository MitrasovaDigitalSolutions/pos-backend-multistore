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
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->index('stock_opname_uid', 'so_items_opname_uid_idx');
            $table->index(['stock_opname_uid', 'product_uid'], 'so_items_opname_product_idx');
            $table->index(['stock_opname_uid', 'selisih'], 'so_items_opname_selisih_idx');
            $table->index(['stock_opname_uid', 'created_at'], 'so_items_opname_created_idx');
            $table->index(['stock_opname_uid', 'updated_at'], 'so_items_opname_updated_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->dropIndex('so_items_opname_uid_idx');
            $table->dropIndex('so_items_opname_product_idx');
            $table->dropIndex('so_items_opname_selisih_idx');
            $table->dropIndex('so_items_opname_created_idx');
            $table->dropIndex('so_items_opname_updated_idx');
        });
    }
};
