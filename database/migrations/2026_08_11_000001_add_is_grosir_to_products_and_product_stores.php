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
            $table->boolean('is_grosir')->default(false)->after('min_qty_grosir');
        });

        Schema::table('product_stores', function (Blueprint $table) {
            $table->boolean('is_grosir')->default(false)->after('min_qty_grosir');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_stores', function (Blueprint $table) {
            $table->dropColumn('is_grosir');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_grosir');
        });
    }
};
