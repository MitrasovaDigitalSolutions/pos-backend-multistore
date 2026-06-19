<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_jasa')->default(false)->after('brand_id');
        });

        // Backfill existing products belonging to "Jasa" category or with "Jasa" in their name
        $jasaCategoryIds = \Illuminate\Support\Facades\DB::table('categories')
            ->whereRaw('LOWER(nama) LIKE ?', ['%jasa%'])
            ->pluck('id');

        \Illuminate\Support\Facades\DB::table('products')
            ->whereIn('category_id', $jasaCategoryIds)
            ->orWhereRaw('LOWER(nama) LIKE ?', ['%jasa%'])
            ->update(['is_jasa' => true, 'stok' => 0]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_jasa');
        });
    }
};
