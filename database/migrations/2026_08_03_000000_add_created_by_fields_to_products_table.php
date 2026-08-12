<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->uuid('created_by_user')->nullable();
            $table->foreign('created_by_user')->references('uid')->on('users')->onDelete('set null');
            $table->string('created_by_toko', 36)->nullable();
            $table->foreign('created_by_toko')->references('uid')->on('stores')->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['created_by_user', 'created_by_toko']);
        });
    }
};
