<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mapping kategori (global) → parent category (per-store).
     * Parent category sudah store-scoped, sehingga pivot ini memberikan
     * mapping yang berbeda per toko tanpa menambah store_uid di categories.
     */
    public function up(): void
    {
        Schema::create('category_parent_category', function (Blueprint $table) {
            $table->uuid('category_uid');
            $table->uuid('parent_category_uid');
            $table->foreign('category_uid')->references('uid')->on('categories')->cascadeOnDelete();
            $table->foreign('parent_category_uid')->references('uid')->on('parent_categories')->cascadeOnDelete();
            $table->primary(['category_uid', 'parent_category_uid']);
        });

        if (Schema::hasColumn('categories', 'parent_category_uid')) {
            $rows = DB::table('categories')->whereNotNull('parent_category_uid')->get(['uid', 'parent_category_uid']);
            foreach ($rows as $row) {
                DB::table('category_parent_category')->insertOrIgnore([
                    'category_uid' => $row->uid,
                    'parent_category_uid' => $row->parent_category_uid,
                ]);
            }

            Schema::table('categories', function (Blueprint $table) {
                $table->dropForeign(['parent_category_uid']);
                $table->dropIndex(['parent_category_uid']);
                $table->dropColumn('parent_category_uid');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('categories', 'parent_category_uid')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->uuid('parent_category_uid')->nullable();
                $table->foreign('parent_category_uid')->references('uid')->on('parent_categories')->nullOnDelete();
                $table->index('parent_category_uid');
            });
        }

        $rows = DB::table('category_parent_category')->get();
        foreach ($rows as $row) {
            DB::table('categories')->where('uid', $row->category_uid)->update(['parent_category_uid' => $row->parent_category_uid]);
        }

        Schema::dropIfExists('category_parent_category');
    }
};
