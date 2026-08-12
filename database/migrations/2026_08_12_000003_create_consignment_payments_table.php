<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consignment_payments', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('store_uid', 36);
            $table->string('nomor_pembayaran')->unique();
            $table->string('consignment_receiving_uid', 36);
            $table->foreign('consignment_receiving_uid')->references('uid')->on('consignment_receivings')->onDelete('restrict');
            $table->integer('jumlah_bayar');
            $table->uuid('cash_account_uid')->nullable();
            $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('set null');
            $table->string('metode_pembayaran', 50);
            $table->date('tanggal_bayar');
            $table->text('catatan')->nullable();
            $table->uuid('user_uid')->nullable();
            $table->foreign('user_uid')->references('uid')->on('users')->onDelete('set null');
            $table->string('status', 20)->default('completed');
            $table->timestamps();

            $table->index('store_uid');
            $table->index('consignment_receiving_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consignment_payments');
    }
};
