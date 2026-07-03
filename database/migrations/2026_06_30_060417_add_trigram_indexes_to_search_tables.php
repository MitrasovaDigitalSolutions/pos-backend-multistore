<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Ensure the pg_trgm extension is available
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm;');

        // Add GIN indexes for fast ILIKE search on products
        DB::statement('CREATE INDEX IF NOT EXISTS products_nama_trgm_idx ON products USING gin (nama gin_trgm_ops);');
        DB::statement('CREATE INDEX IF NOT EXISTS products_merek_trgm_idx ON products USING gin (merek gin_trgm_ops);');

        // Add GIN index for categories
        DB::statement('CREATE INDEX IF NOT EXISTS categories_nama_trgm_idx ON categories USING gin (nama gin_trgm_ops);');

        // Add GIN index for brands
        DB::statement('CREATE INDEX IF NOT EXISTS brands_nama_trgm_idx ON brands USING gin (nama gin_trgm_ops);');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS brands_nama_trgm_idx;');
        DB::statement('DROP INDEX IF EXISTS categories_nama_trgm_idx;');
        DB::statement('DROP INDEX IF EXISTS products_merek_trgm_idx;');
        DB::statement('DROP INDEX IF EXISTS products_nama_trgm_idx;');
    }
};
