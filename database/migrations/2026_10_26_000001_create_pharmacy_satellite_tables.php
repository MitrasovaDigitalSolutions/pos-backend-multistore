<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_batches', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('store_uid', 36)->index();
            $table->string('product_uid', 36)->index();
            $table->string('batch_number');
            $table->date('expired_date')->index();
            $table->decimal('current_stock', 15, 4)->default(0);
            $table->decimal('initial_stock', 15, 4)->default(0);
            $table->decimal('buy_price', 15, 2)->nullable();
            $table->string('status')->default('active'); // 'active', 'expired', 'depleted'
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->onDelete('cascade');
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
            $table->unique(['store_uid', 'product_uid', 'batch_number']);
        });

        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('product_uid', 36)->index();
            $table->string('unit_name');
            $table->decimal('multiplier', 15, 4)->default(1);
            $table->decimal('selling_price', 15, 2)->nullable();
            $table->timestamps();

            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('cascade');
            $table->unique(['product_uid', 'unit_name']);
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('sale_uid', 36)->nullable()->index();
            $table->string('store_uid', 36)->index();
            $table->string('doctor_name');
            $table->string('doctor_sip')->nullable();
            $table->string('patient_name');
            $table->integer('patient_age')->nullable();
            $table->text('patient_address')->nullable();
            $table->date('prescription_date');
            $table->text('notes')->nullable();
            $table->decimal('tuslah_fee', 15, 2)->default(0);
            $table->decimal('embalase_fee', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('sale_uid')->references('uid')->on('sales')->onDelete('set null');
            $table->foreign('store_uid')->references('uid')->on('stores')->onDelete('cascade');
        });

        Schema::create('sale_item_batches', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('sale_item_uid', 36)->index();
            $table->string('product_batch_uid', 36)->index();
            $table->decimal('quantity', 15, 4);
            $table->timestamps();

            $table->foreign('sale_item_uid')->references('uid')->on('sale_items')->onDelete('cascade');
            $table->foreign('product_batch_uid')->references('uid')->on('product_batches')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_item_batches');
        Schema::dropIfExists('prescriptions');
        Schema::dropIfExists('product_unit_conversions');
        Schema::dropIfExists('product_batches');
    }
};
