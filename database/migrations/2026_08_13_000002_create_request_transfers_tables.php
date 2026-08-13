<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_transfers', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('nomor_request');
            $table->string('supplier_uid', 36);
            $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('restrict');
            $table->string('supplier_sales_uid', 36)->nullable();
            $table->foreign('supplier_sales_uid')->references('uid')->on('supplier_sales')->onDelete('set null');
            $table->string('user_uid', 36)->nullable();
            $table->string('status')->default('pending');
            $table->text('catatan')->nullable();
            $table->date('tanggal_request')->nullable();
            $table->timestamps();

            $table->index('supplier_uid');
            $table->index('supplier_sales_uid');
            $table->index('status');
        });

        Schema::create('request_transfer_items', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('request_transfer_uid', 36);
            $table->foreign('request_transfer_uid')->references('uid')->on('request_transfers')->onDelete('cascade');
            $table->uuid('product_uid');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            $table->string('store_uid', 36)->nullable();
            $table->decimal('kuantitas', 15, 3);
            $table->decimal('qty_dipesan', 15, 3)->default(0);
            $table->decimal('qty_dikirim', 15, 3)->default(0);
            $table->timestamps();

            $table->index('request_transfer_uid');
            $table->index('product_uid');
            $table->index('store_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_transfer_items');
        Schema::dropIfExists('request_transfers');
    }
};
