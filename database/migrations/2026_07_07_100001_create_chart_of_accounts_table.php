<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('kode', 20)->unique();
            $table->string('nama', 200);
            $table->string('tipe', 20);
            $table->string('saldo_normal', 10)->default('debit');
            $table->uuid('parent_uid')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('keterangan')->nullable();
            $table->timestamps();

            $table->index('tipe');
        });

        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->foreign('parent_uid')->references('uid')->on('chart_of_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chart_of_accounts');
    }
};