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
            $table->bigInteger('total_biaya_bersih')->default(0)->after('total_biaya_tambahan');
            $table->string('metode_alokasi', 30)->default('actual_hybrid')->after('total_biaya_bersih');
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
                'total_biaya_bersih',
                'metode_alokasi',
            ]);
        });
    }
};
