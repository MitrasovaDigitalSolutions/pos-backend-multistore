<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Index untuk keyset pagination sync offline: ORDER BY updated_at, uid.
     * Tanpa ini, halaman dalam sync scan + sort ulang ribuan row tiap request.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['updated_at', 'uid'], 'products_updated_at_uid_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_updated_at_uid_idx');
        });
    }
};