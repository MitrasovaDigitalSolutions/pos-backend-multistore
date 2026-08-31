<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ponytail: tanggal_po / tanggal_terima / tanggal_request jadi datetime
    // supaya jamnya tercatat, bukan cuma tanggalnya.
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dateTime('tanggal_po')->change();
        });
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->dateTime('tanggal_terima')->nullable()->change();
        });
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->dateTime('tanggal_request')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->date('tanggal_po')->change();
        });
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->date('tanggal_terima')->nullable()->change();
        });
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->date('tanggal_request')->nullable()->change();
        });
    }
};