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
        Schema::create('bom_component_types', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('kode', 50)->unique(); // contoh: 'kain_utama', 'bahan_dasar', 'kemasan', 'aksesoris'
            $table->string('nama', 100);          // contoh: 'Bahan Utama / Kain', 'Bahan Dasar / Pokok'
            $table->string('kategori_bisnis', 50)->default('general'); // 'konveksi', 'fnb', 'percetakan', 'manufaktur', 'general'
            $table->boolean('is_main_driver')->default(false); // apakah komponen ini menjadi driver utama alokasi bahan
            $table->text('deskripsi')->nullable();
            $table->timestamps();

            $table->index('kategori_bisnis');
            $table->index('is_main_driver');
        });

        Schema::table('product_boms', function (Blueprint $table) {
            $table->uuid('component_type_uid')->nullable()->after('kuantitas_standar');
            $table->foreign('component_type_uid')->references('uid')->on('bom_component_types')->onDelete('set null');

            $table->index('component_type_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_boms', function (Blueprint $table) {
            $table->dropForeign(['component_type_uid']);
            $table->dropColumn('component_type_uid');
        });

        Schema::dropIfExists('bom_component_types');
    }
};
