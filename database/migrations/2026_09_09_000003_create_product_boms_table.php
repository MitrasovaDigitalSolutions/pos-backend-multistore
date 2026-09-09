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
        Schema::create('product_boms', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('product_uid');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
            $table->uuid('material_product_uid');
            $table->foreign('material_product_uid')->references('uid')->on('products')->onDelete('restrict');
            $table->decimal('kuantitas_standar', 12, 4);
            $table->string('tipe_komponen', 30)->default('kain_utama'); // kain_utama, rib, aksesoris, hardware, lainnya
            $table->decimal('toleransi_waste_pct', 5, 2)->default(0);
            $table->string('catatan', 255)->nullable();
            $table->timestamps();

            $table->index('product_uid');
            $table->index('material_product_uid');
            $table->unique(['product_uid', 'material_product_uid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_boms');
    }
};
