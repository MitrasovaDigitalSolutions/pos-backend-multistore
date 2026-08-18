<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use Illuminate\Console\Command;

/**
 * Bersihkan row per-store untuk key setting global → sisakan 1 row store_uid null.
 * Aman: kalau row global sudah ada, hapus semua row per-store; kalau belum,
 * keep 1 row jadi null lalu hapus sisanya (tidak tabrakan unique key,store_uid).
 *
 * Usage: php artisan settings:normalize-global
 */
class NormalizeGlobalSettings extends Command
{
    protected $signature = 'settings:normalize-global';

    protected $description = 'Normalisasi setting global: hapus row per-store, sisakan 1 row store_uid null per key';

    public function handle(): int
    {
        $total = 0;

        foreach (AppSetting::globalSettingKeys() as $key) {
            $rows = AppSetting::withoutGlobalScope('store')
                ->where('key', $key)
                ->orderByRaw('store_uid IS NULL DESC')
                ->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $hasGlobal = $rows->first()->store_uid === null;
            $perStore = AppSetting::withoutGlobalScope('store')
                ->where('key', $key)
                ->whereNotNull('store_uid');

            if ($hasGlobal) {
                $deleted = $perStore->delete();
                $total += $deleted;
                $this->line("  {$key}: global sudah ada, {$deleted} row per-store dihapus.");
            } else {
                $keep = $rows->first();
                AppSetting::withoutGlobalScope('store')
                    ->where('uid', $keep->uid)
                    ->update(['store_uid' => null]);
                $deleted = $perStore->delete();
                $total += $deleted;
                $this->line("  {$key}: 1 row jadi global, {$deleted} row per-store dihapus.");
            }
        }

        $this->info("Selesai: {$total} row per-store dibersihkan.");
        return self::SUCCESS;
    }
}