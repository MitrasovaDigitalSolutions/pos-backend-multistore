<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->string('store_uid', 36)->nullable()->after('key');
        });

        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropUnique('app_settings_key_unique');
        });

        Schema::table('app_settings', function (Blueprint $table) {
            $table->unique(['key', 'store_uid']);
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropUnique(['key', 'store_uid']);
            $table->unique('key');
        });

        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn('store_uid');
        });
    }
};
