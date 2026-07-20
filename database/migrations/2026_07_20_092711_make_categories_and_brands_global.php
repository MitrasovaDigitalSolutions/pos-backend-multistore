<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // ponytail: Postgres-only DDL; SQLite tests use fresh migration which never had store_uid
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('store_uid');
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->dropColumn('store_uid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('categories', function (Blueprint $table) {
            $table->uuid('store_uid')->nullable()->index();
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->uuid('store_uid')->nullable()->index();
        });
    }
};
