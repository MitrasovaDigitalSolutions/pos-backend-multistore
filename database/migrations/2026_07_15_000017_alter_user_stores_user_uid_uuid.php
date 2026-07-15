<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // user_stores.user_uid must be uuid to join users.uid (uuid) on Postgres.
    // SQLite (tests) already gets the correct type from the base migration,
    // so this only alters the already-migrated pgsql schema.
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        $type = DB::selectOne(
            "SELECT data_type FROM information_schema.columns
             WHERE table_name = 'user_stores' AND column_name = 'user_uid'"
        );

        if ($type && $type->data_type === 'uuid') {
            return;
        }

        DB::statement('ALTER TABLE user_stores ALTER COLUMN user_uid TYPE uuid USING user_uid::uuid');
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE user_stores ALTER COLUMN user_uid TYPE varchar(36) USING user_uid::varchar(36)');
    }
};
