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
        Schema::create('productions', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36);
            $table->string('nomor_produksi')->unique();
            $table->date('tanggal')->nullable();
            $table->bigInteger('total_biaya_bahan')->default(0);
            $table->decimal('total_qty_output', 12, 3)->default(0);
            $table->text('catatan')->nullable();
            $table->string('status', 20)->default('completed'); // draft, completed, void
            $table->timestamp('voided_at')->nullable();
            $table->uuid('created_by_user')->nullable();
            $table->foreign('created_by_user')->references('uid')->on('users')->onDelete('set null');
            $table->timestamps();

            $table->index('store_uid');
            $table->index('tanggal');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('productions');
    }
};
