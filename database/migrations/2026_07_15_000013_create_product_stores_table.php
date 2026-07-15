<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_stores', function (Blueprint $table) {
    $table->id();
    $table->uuid('product_uid');
    $table->string('store_uid', 36);
            $table->decimal('stok', 10, 3)->default(0);
            $table->integer('harga_beli')->default(0);
            $table->integer('harga_jual')->default(0);
            $table->integer('harga_beli_avg')->nullable();
            $table->decimal('margin', 15, 2)->default(0.00);
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['product_uid', 'store_uid']);
            $table->index('store_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_stores');
    }
};
