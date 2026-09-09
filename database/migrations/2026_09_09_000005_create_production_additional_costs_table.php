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
        Schema::create('production_additional_costs', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('production_uid');
            $table->foreign('production_uid')->references('uid')->on('productions')->onDelete('cascade');
            $table->string('kategori', 30); // btkl_jahit, makloon_luar, bop_listrik, logistik_shuttle, lainnya
            $table->string('nama_biaya', 150);
            $table->bigInteger('nominal')->default(0);
            $table->string('tipe_pembebanan', 30)->default('proporsional_output'); // flat_per_pcs, proporsional_output, khusus_sku
            $table->uuid('target_product_uid')->nullable();
            $table->foreign('target_product_uid')->references('uid')->on('products')->onDelete('set null');
            $table->timestamps();

            $table->index('production_uid');
            $table->index('target_product_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_additional_costs');
    }
};
