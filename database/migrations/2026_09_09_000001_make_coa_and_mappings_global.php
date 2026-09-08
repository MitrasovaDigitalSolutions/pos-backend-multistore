<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make Chart of Accounts (COA) and Transaction COA Mappings GLOBAL master data.
     * Deduplicate COAs by code (kode) and mappings by (transaction_type, slot),
     * remap all referencing foreign keys to the canonical master records,
     * and update schema unique constraints and store_uid columns.
     */
    public function up(): void
    {
        $this->dedupeCoa();
        $this->dedupeMappings();

        // Schema constraint updates
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropUnique(['kode', 'store_uid']);
            $table->unique('kode');
        });

        Schema::table('transaction_coa_mappings', function (Blueprint $table) {
            $table->dropUnique(['transaction_type', 'slot', 'store_uid']);
            $table->unique(['transaction_type', 'slot']);
        });

        if (DB::getDriverName() === 'pgsql') {
            Schema::table('chart_of_accounts', function (Blueprint $table) {
                $table->dropColumn('store_uid');
            });
            Schema::table('transaction_coa_mappings', function (Blueprint $table) {
                $table->dropColumn('store_uid');
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            Schema::table('chart_of_accounts', function (Blueprint $table) {
                $table->string('store_uid', 36)->nullable()->index();
            });
            Schema::table('transaction_coa_mappings', function (Blueprint $table) {
                $table->string('store_uid', 36)->nullable()->index();
            });
        }

        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropUnique(['kode']);
            $table->unique(['kode', 'store_uid']);
        });

        Schema::table('transaction_coa_mappings', function (Blueprint $table) {
            $table->dropUnique(['transaction_type', 'slot']);
            $table->unique(['transaction_type', 'slot', 'store_uid']);
        });
    }

    private function dedupeCoa(): void
    {
        $tables = [
            'general_ledger' => 'chart_of_account_uid',
            'manual_journal_lines' => 'chart_of_account_uid',
            'cash_ledger' => 'chart_of_account_uid',
            'opening_balances' => 'chart_of_account_uid',
            'expense_categories' => 'chart_of_account_uid',
            'transaction_coa_mappings' => 'chart_of_account_uid',
            'asset_categories' => ['coa_asset_uid', 'coa_akumulasi_penyusutan_uid', 'coa_beban_penyusutan_uid'],
            'assets' => 'offset_coa_uid',
            'coa_counterpart_mappings' => ['coa_uid', 'counterpart_coa_uid'],
        ];

        $dupeKodes = DB::table('chart_of_accounts')
            ->select('kode')
            ->groupBy('kode')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('kode');

        foreach ($dupeKodes as $kode) {
            $group = DB::table('chart_of_accounts')
                ->where('kode', $kode)
                ->orderBy('created_at')
                ->get();

            if ($group->count() < 2) {
                continue;
            }

            // Canonical row: preference to row without store_uid (or earliest created)
            $canonical = $group->firstWhere('store_uid', null) ?? $group->first();
            $dupeUids = $group->pluck('uid')->reject(fn ($uid) => $uid === $canonical->uid)->toArray();

            if (empty($dupeUids)) {
                continue;
            }

            // Clear parent_uid self-references/dupe references before updating other tables
            DB::table('chart_of_accounts')
                ->whereIn('parent_uid', $dupeUids)
                ->update(['parent_uid' => $canonical->uid]);

            foreach ($tables as $table => $columns) {
                $columnList = is_array($columns) ? $columns : [$columns];
                foreach ($columnList as $column) {
                    DB::table($table)->whereIn($column, $dupeUids)->update([$column => $canonical->uid]);
                }
            }

            DB::table('chart_of_accounts')->whereIn('uid', $dupeUids)->delete();
        }
    }

    private function dedupeMappings(): void
    {
        $dupeGroups = DB::table('transaction_coa_mappings')
            ->select('transaction_type', 'slot')
            ->groupBy('transaction_type', 'slot')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupeGroups as $target) {
            $group = DB::table('transaction_coa_mappings')
                ->where('transaction_type', $target->transaction_type)
                ->where('slot', $target->slot)
                ->orderBy('created_at')
                ->get();

            if ($group->count() < 2) {
                continue;
            }

            $canonical = $group->firstWhere('store_uid', null) ?? $group->first();
            $dupeUids = $group->pluck('uid')->reject(fn ($uid) => $uid === $canonical->uid)->toArray();

            if (empty($dupeUids)) {
                continue;
            }

            DB::table('general_ledger')->whereIn('transaction_coa_mapping_uid', $dupeUids)->update([
                'transaction_coa_mapping_uid' => $canonical->uid,
            ]);

            DB::table('transaction_coa_mappings')->whereIn('uid', $dupeUids)->delete();
        }
    }
};
