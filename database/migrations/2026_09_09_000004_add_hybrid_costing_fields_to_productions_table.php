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
        Schema::table('productions', function (Blueprint $table) {
            $table->bigInteger('total_biaya_tenaga_kerja')->default(0)->after('total_biaya_bahan');
            $table->bigInteger('total_biaya_overhead')->default(0)->after('total_biaya_tenaga_kerja');
            $table->bigInteger('total_kredit_restan')->default(0)->after('total_biaya_overhead');
            $table->bigInteger('total_kredit_byproduct')->default(0)->after('total_kredit_restan');
            $table->bigInteger('total_biaya_bersih')->default(0)->after('total_kredit_byproduct');
            $table->string('metode_alokasi', 30)->default('actual_hybrid')->after('total_biaya_bersih');
        });

        Schema::table('production_materials', function (Blueprint $table) {
            $table->string('tipe', 30)->default('bahan_terpakai')->after('subtotal'); // bahan_terpakai, restan_kembali
        });

        Schema::table('production_outputs', function (Blueprint $table) {
            $table->string('tipe_output', 30)->default('grade_a')->after('subtotal_hpp'); // grade_a, grade_b, scrap, by_product
            $table->bigInteger('harga_estimasi_jual')->nullable()->after('tipe_output');
            $table->bigInteger('biaya_tambahan_pisah')->default(0)->after('harga_estimasi_jual');
            $table->decimal('alokasi_kain_kg', 12, 4)->default(0)->after('biaya_tambahan_pisah');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn([
                'total_biaya_tenaga_kerja',
                'total_biaya_overhead',
                'total_kredit_restan',
                'total_kredit_byproduct',
                'total_biaya_bersih',
                'metode_alokasi',
            ]);
        });

        Schema::table('production_materials', function (Blueprint $table) {
            $table->dropColumn('tipe');
        });

        Schema::table('production_outputs', function (Blueprint $table) {
            $table->dropColumn([
                'tipe_output',
                'harga_estimasi_jual',
                'biaya_tambahan_pisah',
                'alokasi_kain_kg',
            ]);
        });
    }
};
