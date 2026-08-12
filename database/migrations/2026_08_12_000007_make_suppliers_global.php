<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Suppliers become GLOBAL master data (mirroring categories & brands).
     * Duplicate suppliers (same normalized nama across stores) are merged:
     * the row with most references wins, its uid is stamped onto every
     * referencing row, then the loser rows are deleted.
     */
    public function up(): void
    {
        $this->dedupe();

        // ponytail: Postgres-only DDL — SQLite can't drop an indexed column
        // (suppliers_store_uid_index), and SQLite tests run fresh migrations
        // where the column is simply unused. Mirrors categories/brands pattern.
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('store_uid');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('store_uid', 36)->nullable()->index();
        });
    }

    private function dedupe(): void
    {
        // Tables carrying a supplier_uid FK (supplier_payments does not:
        // it references stock_receivings instead).
        $tables = [
            'purchase_orders' => 'supplier_uid',
            'stock_receivings' => 'supplier_uid',
            'purchase_returns' => 'supplier_uid',
            'supplier_credits' => 'supplier_uid',
            'consignment_receivings' => 'supplier_uid',
        ];

        $dupeNames = DB::table('suppliers')
            ->selectRaw('LOWER(TRIM(nama)) as nama_key')
            ->groupBy(DB::raw('LOWER(TRIM(nama))'))
            ->havingRaw('COUNT(*) > 1')
            ->pluck('nama_key');

        foreach ($dupeNames as $namaKey) {
            $group = DB::table('suppliers')
                ->whereRaw('LOWER(TRIM(nama)) = ?', [$namaKey])
                ->orderBy('created_at')
                ->get();

            if ($group->count() < 2) {
                continue;
            }

            // ponytail: canonical = most references (least row rewriting),
            // tie-break on earliest created_at.
            $canonical = $group->first();
            $maxRefs = -1;

            foreach ($group as $supplier) {
                $refs = 0;
                foreach ($tables as $table => $column) {
                    $refs += DB::table($table)->where($column, $supplier->uid)->count();
                }
                if ($refs > $maxRefs) {
                    $maxRefs = $refs;
                    $canonical = $supplier;
                }
            }

            $dupeUids = $group->pluck('uid')->reject(fn ($uid) => $uid === $canonical->uid);

            foreach ($tables as $table => $column) {
                DB::table($table)->whereIn($column, $dupeUids)->update([$column => $canonical->uid]);
            }

            DB::table('suppliers')->whereIn('uid', $dupeUids)->delete();
        }
    }
};
