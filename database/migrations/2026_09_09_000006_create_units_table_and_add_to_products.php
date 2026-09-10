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
        Schema::create('units', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('nama', 100)->unique();
            $table->string('simbol', 30)->unique();
            $table->string('tipe', 30)->default('kuantitas'); // kuantitas, berat, panjang, volume, luas, lainnya
            $table->text('deskripsi')->nullable();
            $table->timestamps();

            $table->index('tipe');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->uuid('unit_uid')->nullable()->after('brand_uid');
            $table->foreign('unit_uid')->references('uid')->on('units')->onDelete('set null');
            $table->string('satuan', 30)->default('Pcs')->after('nama');

            $table->index('unit_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['unit_uid']);
            $table->dropColumn(['unit_uid', 'satuan']);
        });

        Schema::dropIfExists('units');
    }
};
