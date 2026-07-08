<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_payments', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid')->nullable();

            // Relations
            $table->uuid('member_uid');
            $table->uuid('user_uid');
            $table->uuid('cash_account_uid');
            $table->uuid('cash_drawer_session_uid')->nullable();
            $table->uuid('cash_drawer_movement_uid')->nullable();

            // Payment identification
            $table->string('nomor_pembayaran', 30)->unique();

            // Amount
            $table->bigInteger('jumlah_bayar');

            // Payment method
            $table->string('metode_pembayaran', 50); // cash, card

            // Cash-specific fields
            $table->bigInteger('cash_received')->nullable();
            $table->bigInteger('kembalian')->nullable();

            // Card-specific fields
            $table->string('jenis_kartu')->nullable();       // debit, kredit
            $table->string('nomor_kartu_akhir', 4)->nullable();
            $table->string('referensi_edc', 50)->nullable();

            // Debt tracking snapshot
            $table->bigInteger('hutang_sebelum');
            $table->bigInteger('hutang_sesudah');

            // Dates & notes
            $table->date('tanggal_bayar');
            $table->text('catatan')->nullable();

            // Status / void
            $table->string('status', 15)->default('completed');
            $table->text('catatan_void')->nullable();
            $table->uuid('void_by_uid')->nullable();
            $table->timestamp('voided_at')->nullable();

            $table->timestamps();

            // Foreign keys
            $table->foreign('member_uid')->references('uid')->on('members')->onDelete('restrict');
            $table->foreign('user_uid')->references('uid')->on('users')->onDelete('restrict');
            $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->onDelete('restrict');
            $table->foreign('cash_drawer_session_uid')->references('uid')->on('cash_drawer_sessions')->onDelete('set null');
            $table->foreign('cash_drawer_movement_uid')->references('uid')->on('cash_drawer_movements')->onDelete('set null');
            $table->foreign('void_by_uid')->references('uid')->on('users')->onDelete('set null');

            // Indexes
            $table->index('member_uid');
            $table->index('user_uid');
            $table->index('cash_account_uid');
            $table->index('tanggal_bayar');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_payments');
    }
};
