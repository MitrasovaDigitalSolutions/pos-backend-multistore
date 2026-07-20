<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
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
        Schema::table('categories', function (Blueprint $table) {
            $table->uuid('store_uid')->nullable()->index();
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->uuid('store_uid')->nullable()->index();
        });
    }
};
