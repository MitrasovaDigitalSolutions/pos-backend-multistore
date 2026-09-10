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
        Schema::create('production_additional_costs', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('production_uid');
            $table->foreign('production_uid')->references('uid')->on('productions')->onDelete('cascade');
            $table->string('nama_biaya', 150); // Contoh: 'Ongkos Jahit Makloon', 'Sablon Logo', 'BOP Listrik'
            $table->bigInteger('nominal')->default(0);
            $table->timestamps();

            $table->index('production_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_additional_costs');
    }
};
