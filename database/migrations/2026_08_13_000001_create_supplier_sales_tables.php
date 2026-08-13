<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_sales', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('supplier_uid', 36);
            $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('cascade');
            $table->string('nama');
            $table->text('keterangan')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('supplier_sale_items', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('supplier_sales_uid', 36);
            $table->foreign('supplier_sales_uid')->references('uid')->on('supplier_sales')->onDelete('cascade');
            $table->uuid('product_uid');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            $table->integer('harga_estimasi')->default(0);
            $table->timestamps();

            $table->unique(['supplier_sales_uid', 'product_uid']);
            $table->index('product_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_sale_items');
        Schema::dropIfExists('supplier_sales');
    }
};
