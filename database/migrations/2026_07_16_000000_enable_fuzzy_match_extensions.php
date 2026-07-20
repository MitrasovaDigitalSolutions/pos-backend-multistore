<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ponytail: CREATE EXTENSION butuh superuser; role app sudah terbukti punya privilege di env ini.
// Kalau di env lain gagal, enable manual via psql sebagai user postgres:
//   CREATE EXTENSION IF NOT EXISTS fuzzystrmatch;
//   CREATE EXTENSION IF NOT EXISTS pg_trgm;
//   CREATE INDEX CONCURRENTLY products_nama_trgm_idx ON products USING GIST (nama gist_trgm_ops);
return new class extends Migration
{
    public function up(): void
    {
        // ponytail: Postgres-only; SQLite/SQL Server skip silently
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS fuzzystrmatch');

        // GiST index buat operator trigram % biar similarity search cepat di tabel besar.
        // CONCURRENTLY nggak bisa di dalam transaction; Laravel migration wrap transaction,
        // jadi disable dulu.
        DB::statement('CREATE INDEX IF NOT EXISTS products_nama_trgm_idx ON products USING GIST (nama gist_trgm_ops)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS products_nama_trgm_idx');
        // ponytail: extension nggak di-drop karena mungkin dipakai tempat lain; drop manual kalau yakin.
    }
};