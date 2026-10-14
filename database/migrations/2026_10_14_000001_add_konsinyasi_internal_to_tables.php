<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->string('tipe_transfer', 30)->default('reguler')->after('nomor_transfer');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->decimal('harga_pasok_pusat', 15, 2)->nullable()->after('harga_beli_avg');
            $table->decimal('harga_jual_pusat', 15, 2)->nullable()->after('harga_pasok_pusat');
        });

        Schema::table('product_stores', function (Blueprint $table) {
            $table->boolean('is_konsinyasi_internal')->default(false)->after('is_konsinyasi');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->boolean('is_konsinyasi_internal')->default(false)->after('harga_beli');
            $table->decimal('harga_pasok', 15, 2)->default(0)->after('is_konsinyasi_internal');
            $table->decimal('fee_komisi_toko', 15, 2)->default(0)->after('harga_pasok');
            $table->string('remittance_status', 30)->default('none')->after('fee_komisi_toko');
            $table->uuid('store_remittance_uid')->nullable()->after('remittance_status');
            $table->index(['store_uid', 'remittance_status']);
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex(['store_uid', 'remittance_status']);
            $table->dropColumn([
                'is_konsinyasi_internal',
                'harga_pasok',
                'fee_komisi_toko',
                'remittance_status',
                'store_remittance_uid',
            ]);
        });

        Schema::table('product_stores', function (Blueprint $table) {
            $table->dropColumn('is_konsinyasi_internal');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['harga_pasok_pusat', 'harga_jual_pusat']);
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn('tipe_transfer');
        });
    }
};
