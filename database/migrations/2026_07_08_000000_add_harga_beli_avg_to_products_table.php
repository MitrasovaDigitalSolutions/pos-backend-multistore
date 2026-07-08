<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->integer('harga_beli_avg')->nullable()->after('harga_beli');
        });

        // Backfill existing products with their current harga_beli as a starting value
        DB::statement('UPDATE products SET harga_beli_avg = COALESCE(harga_beli, 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('harga_beli_avg');
        });
    }
};
