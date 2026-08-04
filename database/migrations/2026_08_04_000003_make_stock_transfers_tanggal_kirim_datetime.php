<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ponytail: tanggal_kirim becomes datetime so Surat Jalan can show the time
    // the transfer was sent, not just the date.
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dateTime('tanggal_kirim')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->date('tanggal_kirim')->nullable()->change();
        });
    }
};
