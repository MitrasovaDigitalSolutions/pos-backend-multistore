<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make Asset Categories GLOBAL master data.
     * Deduplicate asset categories by code (kode), remap referencing assets to canonical categories,
     * drop store_uid column, and update unique constraint on kode.
     */
    public function up(): void
    {
        $this->dedupeAssetCategories();

        Schema::table('asset_categories', function (Blueprint $table) {
            $table->dropIndex(['store_uid', 'kode']);
            $table->unique('kode');
        });

        if (DB::getDriverName() === 'pgsql') {
            Schema::table('asset_categories', function (Blueprint $table) {
                $table->dropColumn('store_uid');
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            Schema::table('asset_categories', function (Blueprint $table) {
                $table->string('store_uid', 36)->nullable()->index();
            });
        }

        Schema::table('asset_categories', function (Blueprint $table) {
            $table->dropUnique(['kode']);
            $table->index(['store_uid', 'kode']);
        });
    }

    private function dedupeAssetCategories(): void
    {
        $dupeKodes = DB::table('asset_categories')
            ->select('kode')
            ->groupBy('kode')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('kode');

        foreach ($dupeKodes as $kode) {
            $records = DB::table('asset_categories')
                ->where('kode', $kode)
                ->orderBy('created_at', 'asc')
                ->get();

            $canonical = $records->first();
            $duplicateUids = $records->slice(1)->pluck('uid')->all();

            if (!empty($duplicateUids)) {
                DB::table('assets')
                    ->whereIn('asset_category_uid', $duplicateUids)
                    ->update(['asset_category_uid' => $canonical->uid]);

                DB::table('asset_categories')
                    ->whereIn('uid', $duplicateUids)
                    ->delete();
            }
        }
    }
};
