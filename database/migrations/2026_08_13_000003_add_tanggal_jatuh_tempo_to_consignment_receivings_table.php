<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consignment_receivings', function (Blueprint $table) {
            // Nullable di DB (data lama tidak punya nilai); wajib di-enforce di API layer.
            $table->date('tanggal_jatuh_tempo')->nullable()->after('tanggal_terima');
        });
    }

    public function down(): void
    {
        Schema::table('consignment_receivings', function (Blueprint $table) {
            $table->dropColumn('tanggal_jatuh_tempo');
        });
    }
};
