<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->unsignedBigInteger('harga_beli')->default(0)->after('harga_satuan');
        });

        DB::statement('UPDATE sale_items SET harga_beli = COALESCE((SELECT harga_beli FROM products WHERE products.id = sale_items.product_id), 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('harga_beli');
        });
    }
};
