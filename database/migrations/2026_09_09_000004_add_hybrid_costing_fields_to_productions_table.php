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
            $table->bigInteger('total_biaya_tambahan')->default(0)->after('total_biaya_bahan');
            $table->bigInteger('total_kredit_restan')->default(0)->after('total_biaya_tambahan');
            $table->bigInteger('total_biaya_bersih')->default(0)->after('total_kredit_restan');
            $table->string('metode_alokasi', 30)->default('actual_hybrid')->after('total_biaya_bersih');
        });

        Schema::table('production_materials', function (Blueprint $table) {
            $table->string('tipe', 30)->default('bahan_terpakai')->after('subtotal'); // bahan_terpakai, restan_kembali
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn([
                'total_biaya_tambahan',
                'total_kredit_restan',
                'total_biaya_bersih',
                'metode_alokasi',
            ]);
        });

        Schema::table('production_materials', function (Blueprint $table) {
            $table->dropColumn('tipe');
        });
    }
};
