<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->index();
            $table->string('nama_racikan');
            $table->string('jenis_racikan')->default('puyer'); // puyer, kapsul, salep, sirup, tetes, lainnya
            $table->string('aturan_pakai')->nullable();
            $table->decimal('tuslah_fee', 15, 2)->default(0);
            $table->decimal('embalase_fee', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->onDelete('cascade');
        });

        Schema::create('prescription_ingredients', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('prescription_uid')->index();
            $table->uuid('product_uid')->index();
            $table->string('nama_produk');
            $table->decimal('kuantitas', 15, 4);
            $table->string('dosis')->nullable();
            $table->timestamps();

            $table->foreign('prescription_uid')->references('uid')->on('prescriptions')->onDelete('cascade');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
        });

        Schema::create('prescription_histories', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('sale_uid')->index();
            $table->uuid('prescription_uid')->nullable()->index();
            $table->string('nama_racikan');
            $table->string('jenis_racikan')->default('puyer');
            $table->integer('jumlah_kemasan')->default(1);
            $table->string('aturan_pakai')->nullable();
            $table->decimal('tuslah_fee', 15, 2)->default(0);
            $table->decimal('embalase_fee', 15, 2)->default(0);
            $table->decimal('total_harga', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('sale_uid')->references('uid')->on('sales')->onDelete('cascade');
            $table->foreign('prescription_uid')->references('uid')->on('prescriptions')->onDelete('set null');
        });

        Schema::create('prescription_history_ingredients', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('prescription_history_uid')->index();
            $table->uuid('product_uid')->index();
            $table->string('nama_produk');
            $table->decimal('kuantitas', 15, 4);
            $table->decimal('harga_satuan', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('prescription_history_uid')->references('uid')->on('prescription_histories')->onDelete('cascade');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_history_ingredients');
        Schema::dropIfExists('prescription_histories');
        Schema::dropIfExists('prescription_ingredients');
        Schema::dropIfExists('prescriptions');
    }
};
