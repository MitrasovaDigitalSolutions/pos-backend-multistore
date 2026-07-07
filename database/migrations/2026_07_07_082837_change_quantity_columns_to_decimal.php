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
            $table->decimal('stok', 10, 3)->default(0)->change();
        });
        
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('kuantitas', 10, 3)->default(0)->change();
        });
        
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('kuantitas', 10, 3)->default(0)->change();
            $table->decimal('stok_sebelum', 10, 3)->default(0)->change();
            $table->decimal('stok_sesudah', 10, 3)->default(0)->change();
        });
        
        Schema::table('stock_receiving_items', function (Blueprint $table) {
            $table->decimal('kuantitas', 10, 3)->default(0)->change();
        });
        
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->decimal('stok_sistem', 10, 3)->default(0)->change();
            $table->decimal('stok_fisik', 10, 3)->default(0)->change();
            $table->decimal('selisih', 10, 3)->default(0)->change();
        });
        
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->decimal('kuantitas', 10, 3)->default(0)->change();
            $table->decimal('kuantitas_diterima', 10, 3)->default(0)->change();
        });
        
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->decimal('kuantitas', 10, 3)->default(0)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->integer('stok')->change();
        });
        
        Schema::table('sale_items', function (Blueprint $table) {
            $table->integer('kuantitas')->change();
        });
        
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->integer('kuantitas')->change();
            $table->integer('stok_sebelum')->change();
            $table->integer('stok_sesudah')->change();
        });
        
        Schema::table('stock_receiving_items', function (Blueprint $table) {
            $table->integer('kuantitas')->change();
        });
        
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->integer('stok_sistem')->change();
            $table->integer('stok_fisik')->change();
            $table->integer('selisih')->change();
        });
        
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->integer('kuantitas')->change();
            $table->integer('kuantitas_diterima')->change();
        });
        
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->integer('kuantitas')->change();
        });
    }
};
