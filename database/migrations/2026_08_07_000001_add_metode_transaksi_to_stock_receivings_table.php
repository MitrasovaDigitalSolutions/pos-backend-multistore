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
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->string('metode_transaksi', 10)->default('credit')->after('status_pembayaran');
            $table->uuid('cash_account_uid')->nullable()->after('metode_transaksi');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->dropColumn(['metode_transaksi', 'cash_account_uid']);
        });
    }
};