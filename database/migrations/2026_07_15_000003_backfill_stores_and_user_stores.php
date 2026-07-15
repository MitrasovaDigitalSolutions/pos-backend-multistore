<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::getConnection()->statement("
            INSERT INTO stores (uid, nama, is_active, created_at, updated_at) 
            SELECT DISTINCT store_uid, store_uid, true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP 
            FROM users 
            WHERE store_uid IS NOT NULL AND store_uid <> ''
        ");

        Schema::getConnection()->statement("
            INSERT INTO user_stores (user_uid, store_uid, is_default, created_at, updated_at) 
            SELECT uid, store_uid, true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP 
            FROM users 
            WHERE store_uid IS NOT NULL AND store_uid <> ''
        ");
    }

    public function down(): void
    {
        DB::table('user_stores')->delete();
        DB::table('stores')->delete();
    }
};
