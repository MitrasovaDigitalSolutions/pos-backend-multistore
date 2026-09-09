<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->date('tanggal_mulai')->nullable()->after('nomor_produksi');
            $table->date('tanggal_selesai')->nullable()->after('tanggal_mulai');

            $table->index('tanggal_mulai');
            $table->index('tanggal_selesai');
        });

        // Backfill existing records: set tanggal_mulai to tanggal, and tanggal_selesai if completed.
        DB::table('productions')->whereNull('tanggal_mulai')->update([
            'tanggal_mulai' => DB::raw('tanggal'),
            'tanggal_selesai' => DB::raw("CASE WHEN status = 'completed' THEN tanggal ELSE NULL END"),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropIndex(['tanggal_mulai']);
            $table->dropIndex(['tanggal_selesai']);
            $table->dropColumn(['tanggal_mulai', 'tanggal_selesai']);
        });
    }
};
