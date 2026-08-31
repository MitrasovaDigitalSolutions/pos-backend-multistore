<?php

namespace App\Console\Commands;

use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Normalisasi uid store non-UUID (mis. '1', 'pusat-001') jadi UUID.
 * Update stores.uid + semua kolom yang mereferensikan stores.uid
 * (kolom store_uid + kolom FK lain) dalam 1 transaksi.
 * Idempotent: store yang uid-nya sudah UUID dilewati.
 *
 * Postgres only (pakai session_replication_role untuk bypass FK RESTRICT).
 * Usage: php artisan stores:normalize-uids
 */
class NormalizeStoreUids extends Command
{
    protected $signature = 'stores:normalize-uids';

    protected $description = 'Ubah uid store non-UUID jadi UUID (stores + semua kolom referensi)';

    public function handle(): int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('Command ini khusus Postgres (butuh session_replication_role).');
            return self::FAILURE;
        }

        $targets = Store::all()->filter(fn (Store $s) => ! Str::isUuid($s->uid));

        if ($targets->isEmpty()) {
            $this->info('Semua uid store sudah UUID.');
            return self::SUCCESS;
        }

        // Semua kolom yang menyimpan referensi ke stores.uid:
        // 1) kolom bernama store_uid, 2) kolom FK yang menunjuk ke stores.
        $columns = collect(DB::select(
            "SELECT table_name, column_name FROM information_schema.columns
             WHERE table_schema = current_schema() AND column_name = 'store_uid'"
        ))->map(fn ($c) => [$c->table_name, $c->column_name]);

        $fkColumns = collect(DB::select(
            "SELECT tc.table_name, kcu.column_name
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
             JOIN information_schema.constraint_column_usage ccu
               ON tc.constraint_name = ccu.constraint_name AND tc.table_schema = ccu.table_schema
             WHERE tc.constraint_type = 'FOREIGN KEY'
               AND ccu.table_name = 'stores' AND ccu.table_schema = current_schema()"
        ))->map(fn ($c) => [$c->table_name, $c->column_name]);

        $refs = $columns->merge($fkColumns)->unique()->values();

        DB::statement('SET session_replication_role = replica');
        try {
            DB::transaction(function () use ($targets, $refs) {
                foreach ($targets as $store) {
                    $newUid = (string) Str::uuid();
                    $this->line("  {$store->uid} ({$store->nama}) -> {$newUid}");

                    foreach ($refs as [$table, $column]) {
                        DB::table($table)->where($column, $store->uid)->update([$column => $newUid]);
                    }
                    DB::table('stores')->where('uid', $store->uid)->update(['uid' => $newUid]);
                }
            });
        } finally {
            DB::statement('SET session_replication_role = DEFAULT');
        }

        $this->info("Selesai: {$targets->count()} store dinormalisasi, " . $refs->count() . " kolom referensi di-update.");
        return self::SUCCESS;
    }
}