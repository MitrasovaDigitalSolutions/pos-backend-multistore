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
            if (!Schema::hasColumn('categories', 'parent_category_uid')) {
                $table->uuid('parent_category_uid')->nullable();
                $table->foreign('parent_category_uid')->references('uid')->on('parent_categories')->nullOnDelete();
                $table->index('parent_category_uid');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            if (Schema::hasColumn('categories', 'parent_category_uid')) {
                $table->dropForeign(['parent_category_uid']);
                $table->dropIndex(['parent_category_uid']);
                $table->dropColumn('parent_category_uid');
            }
        });
    }
};
