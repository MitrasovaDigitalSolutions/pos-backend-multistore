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
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('harga_grosir')->nullable()->after('harga_jual');
            $table->unsignedInteger('min_qty_grosir')->nullable()->after('harga_grosir');
        });

        Schema::table('product_stores', function (Blueprint $table) {
            $table->unsignedInteger('harga_grosir')->nullable()->after('harga_jual');
            $table->unsignedInteger('min_qty_grosir')->nullable()->after('harga_grosir');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_stores', function (Blueprint $table) {
            $table->dropColumn(['harga_grosir', 'min_qty_grosir']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['harga_grosir', 'min_qty_grosir']);
        });
    }
};
