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
        Schema::table('cash_accounts', function (Blueprint $table) {
            $table->string('nomor_rekening', 50)->nullable()->after('tipe');
            $table->text('deskripsi')->nullable()->after('nomor_rekening');
            $table->boolean('is_active')->default(true)->after('saldo');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cash_accounts', function (Blueprint $table) {
            $table->dropColumn(['nomor_rekening', 'deskripsi', 'is_active']);
        });
    }
};
