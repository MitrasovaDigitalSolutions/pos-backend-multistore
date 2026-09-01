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
        Schema::create('production_outputs', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('production_uid', 36);
            $table->foreign('production_uid')->references('uid')->on('productions')->onDelete('cascade');
            $table->string('product_uid', 36);
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
            $table->decimal('kuantitas', 12, 3)->default(0);
            $table->bigInteger('hpp_satuan')->default(0);
            $table->bigInteger('subtotal_hpp')->default(0);
            $table->boolean('update_harga_jual')->default(false);
            $table->bigInteger('harga_jual_lama')->nullable();
            $table->bigInteger('harga_jual_baru')->nullable();
            $table->decimal('margin_baru', 5, 2)->nullable();
            $table->timestamps();

            $table->index('production_uid');
            $table->index('product_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_outputs');
    }
};
