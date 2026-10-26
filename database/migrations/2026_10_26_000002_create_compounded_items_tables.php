<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->string('doctor_name')->nullable()->change();
            $table->string('patient_name')->nullable()->change();
            $table->date('prescription_date')->nullable()->change();
        });

        Schema::table('sale_item_batches', function (Blueprint $table) {
            $table->uuid('sale_item_uid')->nullable()->change();
        });

        Schema::create('compounded_items', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('sale_uid')->index();
            $table->uuid('prescription_uid')->nullable()->index();
            $table->string('nama_racikan');
            $table->string('jenis_racikan')->default('puyer'); // puyer, kapsul, salep, sirup, tetes, lainnya
            $table->integer('jumlah_kemasan')->default(1);
            $table->string('aturan_pakai')->nullable();
            $table->decimal('tuslah_fee', 15, 2)->default(0);
            $table->decimal('embalase_fee', 15, 2)->default(0);
            $table->decimal('total_harga', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('sale_uid')->references('uid')->on('sales')->onDelete('cascade');
            $table->foreign('prescription_uid')->references('uid')->on('prescriptions')->onDelete('set null');
        });

        Schema::create('compounded_item_ingredients', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('compounded_item_uid')->index();
            $table->uuid('product_uid')->index();
            $table->string('nama_produk');
            $table->decimal('kuantitas', 15, 4);
            $table->string('dosis_per_kemasan')->nullable();
            $table->decimal('harga_satuan', 15, 2);
            $table->decimal('subtotal', 15, 2);
            $table->timestamps();

            $table->foreign('compounded_item_uid')->references('uid')->on('compounded_items')->onDelete('cascade');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compounded_item_ingredients');
        Schema::dropIfExists('compounded_items');
    }
};
