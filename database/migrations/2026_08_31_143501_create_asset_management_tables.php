<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->nullable()->index();
            $table->string('kode', 50);
            $table->string('nama', 150);
            $table->uuid('coa_asset_uid');
            $table->uuid('coa_akumulasi_penyusutan_uid');
            $table->uuid('coa_beban_penyusutan_uid');
            $table->text('keterangan')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->nullOnDelete();
            $table->foreign('coa_asset_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign('coa_akumulasi_penyusutan_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign('coa_beban_penyusutan_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->index(['store_uid', 'kode']);
        });

        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->nullable()->index();
            $table->string('nomor_aset', 50);
            $table->uuid('asset_category_uid');
            $table->string('nama', 255);
            $table->string('kode_aset', 100)->nullable();
            $table->date('tanggal_perolehan');
            $table->unsignedBigInteger('harga_perolehan');
            $table->unsignedBigInteger('nilai_residu')->default(0);
            $table->unsignedBigInteger('total_penyusutan')->default(0);
            $table->unsignedBigInteger('nilai_buku');
            $table->string('sumber_perolehan', 20)->default('kas'); // 'kas' or 'non_kas'
            $table->uuid('cash_account_uid')->nullable();
            $table->uuid('offset_coa_uid')->nullable();
            $table->string('status', 30)->default('aktif'); // 'aktif', 'habis_susut', 'dijual', 'dihapus'
            $table->text('catatan')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->nullOnDelete();
            $table->foreign('asset_category_uid')->references('uid')->on('asset_categories')->restrictOnDelete();
            $table->foreign('cash_account_uid')->references('uid')->on('cash_accounts')->nullOnDelete();
            $table->foreign('offset_coa_uid')->references('uid')->on('chart_of_accounts')->nullOnDelete();
            $table->foreign('created_by')->references('uid')->on('users')->nullOnDelete();
            
            $table->index(['store_uid', 'nomor_aset']);
            $table->index('tanggal_perolehan');
            $table->index('status');
        });

        Schema::create('asset_penyusutans', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->nullable()->index();
            $table->string('nomor_transaksi', 50);
            $table->uuid('asset_uid');
            $table->date('tanggal');
            $table->unsignedBigInteger('nominal');
            $table->unsignedBigInteger('nilai_buku_sebelum');
            $table->unsignedBigInteger('nilai_buku_sesudah');
            $table->string('keterangan', 255)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->nullOnDelete();
            $table->foreign('asset_uid')->references('uid')->on('assets')->cascadeOnDelete();
            $table->foreign('created_by')->references('uid')->on('users')->nullOnDelete();

            $table->index(['store_uid', 'nomor_transaksi']);
            $table->index('tanggal');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_penyusutans');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('asset_categories');
    }
};
