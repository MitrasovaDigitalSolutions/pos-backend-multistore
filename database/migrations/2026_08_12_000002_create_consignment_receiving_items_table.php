<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consignment_receiving_items', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('consignment_receiving_uid', 36);
            $table->foreign('consignment_receiving_uid')->references('uid')->on('consignment_receivings')->onDelete('cascade');
            $table->uuid('product_uid');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            $table->decimal('kuantitas', 15, 3);
            $table->integer('harga_beli')->default(0);
            $table->decimal('qty_terjual', 15, 3)->default(0);
            $table->decimal('qty_diretur', 15, 3)->default(0);
            $table->boolean('update_harga_jual')->default(false);
            $table->integer('harga_jual_baru')->nullable();
            $table->decimal('margin_baru', 15, 2)->nullable();
            $table->timestamps();

            $table->index('consignment_receiving_uid');
            $table->index('product_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consignment_receiving_items');
    }
};
