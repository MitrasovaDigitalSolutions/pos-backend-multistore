<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ponytail: kuantitas aktual yang sampai di tujuan. Null = belum receive.
        // Gap (kuantitas - kuantitas_diterima) = discrepancy (barang hilang/rusak di jalan).
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->decimal('kuantitas_diterima', 12, 3)->nullable()->after('kuantitas');
            $table->text('keterangan')->nullable()->after('kuantitas_diterima');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['kuantitas_diterima', 'keterangan']);
        });
    }
};