<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->date('tanggal_jual')->nullable()->after('status');
            $table->unsignedBigInteger('nominal_jual')->nullable()->after('tanggal_jual');
            $table->unsignedBigInteger('nilai_buku_saat_jual')->nullable()->after('nominal_jual');
            $table->bigInteger('selisih_jual')->nullable()->after('nilai_buku_saat_jual');
            $table->uuid('jual_cash_account_uid')->nullable()->after('selisih_jual');
            $table->uuid('jual_offset_coa_uid')->nullable()->after('jual_cash_account_uid');
            $table->text('catatan_jual')->nullable()->after('jual_offset_coa_uid');

            $table->foreign('jual_cash_account_uid')->references('uid')->on('cash_accounts')->nullOnDelete();
            $table->foreign('jual_offset_coa_uid')->references('uid')->on('chart_of_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropForeign(['jual_cash_account_uid']);
            $table->dropForeign(['jual_offset_coa_uid']);
            $table->dropColumn([
                'tanggal_jual',
                'nominal_jual',
                'nilai_buku_saat_jual',
                'selisih_jual',
                'jual_cash_account_uid',
                'jual_offset_coa_uid',
                'catatan_jual',
            ]);
        });
    }
};
