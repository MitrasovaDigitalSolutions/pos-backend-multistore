<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ponytail: functional unique indexes on LOWER() + store_uid — case-insensitive per-store uniqueness.
        // Postgres supports expression indexes; Blueprint doesn't, so raw SQL.
        DB::statement('CREATE UNIQUE INDEX members_nama_store_unique ON members (LOWER(nama), store_uid)');
        DB::statement('DROP INDEX IF EXISTS members_email_store_unique');
        DB::statement('CREATE UNIQUE INDEX members_email_store_unique ON members (LOWER(email), store_uid)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS members_nama_store_unique');
        DB::statement('DROP INDEX IF EXISTS members_email_store_unique');
    }
};