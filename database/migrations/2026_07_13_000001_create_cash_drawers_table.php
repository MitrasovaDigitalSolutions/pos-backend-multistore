<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cash_drawers')) {
            Schema::create('cash_drawers', function (Blueprint $table) {
                $table->uuid('uid')->primary();
                $table->string('store_uid');
                $table->string('nama', 100);
                $table->bigInteger('saldo')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn('cash_drawer_sessions', 'cash_drawer_uid')) {
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->uuid('cash_drawer_uid')->nullable()->after('store_uid');
                $table->foreign('cash_drawer_uid')->references('uid')->on('cash_drawers')->onDelete('set null');
                $table->index('cash_drawer_uid');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cash_drawer_sessions', 'cash_drawer_uid')) {
            Schema::table('cash_drawer_sessions', function (Blueprint $table) {
                $table->dropForeign(['cash_drawer_uid']);
                $table->dropIndex(['cash_drawer_uid']);
                $table->dropColumn('cash_drawer_uid');
            });
        }

        Schema::dropIfExists('cash_drawers');
    }
};
