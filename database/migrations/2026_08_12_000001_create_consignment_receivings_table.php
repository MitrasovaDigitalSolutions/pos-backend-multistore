<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consignment_receivings', function (Blueprint $table) {
            $table->string('uid', 36)->primary();
            $table->string('store_uid', 36);
            $table->string('nomor_konsinyasi')->unique();
            $table->uuid('supplier_uid')->nullable();
            $table->foreign('supplier_uid')->references('uid')->on('suppliers')->onDelete('set null');
            $table->string('supplier')->nullable();
            $table->uuid('user_uid')->nullable();
            $table->foreign('user_uid')->references('uid')->on('users')->onDelete('set null');
            $table->date('tanggal_terima')->nullable();
            $table->text('catatan')->nullable();
            $table->string('status', 20)->default('draft'); // draft, completed, closed, void
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index('store_uid');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consignment_receivings');
    }
};
