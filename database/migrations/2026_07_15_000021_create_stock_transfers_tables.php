<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('store_uid_source', 36);
            $table->foreign('store_uid_source')->references('uid')->on('stores')->onDelete('restrict');
            $table->string('store_uid_destination', 36);
            $table->foreign('store_uid_destination')->references('uid')->on('stores')->onDelete('restrict');
            $table->string('nomor_transfer')->unique();
            $table->string('status', 20)->default('draft'); // draft, in_transit, received, cancelled
            $table->string('user_uid_source', 36)->nullable();
            $table->foreign('user_uid_source')->references('uid')->on('users')->onDelete('set null');
            $table->string('user_uid_destination', 36)->nullable();
            $table->foreign('user_uid_destination')->references('uid')->on('users')->onDelete('set null');
            $table->text('catatan')->nullable();
            $table->date('tanggal_kirim')->nullable();
            $table->date('tanggal_terima')->nullable();
            $table->timestamps();

            $table->index('store_uid_source');
            $table->index('store_uid_destination');
            $table->index('status');
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('stock_transfer_uid', 36);
            $table->foreign('stock_transfer_uid')->references('uid')->on('stock_transfers')->onDelete('cascade');
            $table->string('product_uid', 36);
            $table->foreign('product_uid')->references('uid')->on('products')->onDelete('restrict');
            $table->decimal('kuantitas', 15, 3);
            $table->decimal('stok_sebelum_source', 15, 3)->nullable();
            $table->decimal('stok_sesudah_source', 15, 3)->nullable();
            $table->decimal('stok_sebelum_dest', 15, 3)->nullable();
            $table->decimal('stok_sesudah_dest', 15, 3)->nullable();
            $table->integer('harga_beli_avg')->default(0);
            $table->timestamps();

            $table->index('stock_transfer_uid');
            $table->index('product_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
    }
};