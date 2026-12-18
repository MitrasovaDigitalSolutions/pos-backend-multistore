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
        Schema::table('product_price_logs', function (Blueprint $table) {
            $table->string('store_uid', 36)->nullable()->after('product_uid');
            $table->integer('harga_beli_avg_lama')->nullable()->after('harga_beli_baru');
            $table->integer('harga_beli_avg_baru')->nullable()->after('harga_beli_avg_lama');

            $table->foreign('store_uid')
                ->references('uid')
                ->on('stores')
                ->nullOnDelete();

            $table->index(['store_uid', 'product_uid', 'created_at'], 'ppl_store_product_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_price_logs', function (Blueprint $table) {
            $table->dropForeign(['store_uid']);
            $table->dropIndex('ppl_store_product_created_idx');
            $table->dropColumn(['store_uid', 'harga_beli_avg_lama', 'harga_beli_avg_baru']);
        });
    }
};
