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
            $deleted = AppSetting::normalizeGlobalKey($key);
            $total += $deleted;
            $this->line("  {$key}: {$deleted} row dihapus (sisakan 1 row global).");
        }

        $this->info("Selesai: {$total} row dibersihkan.");
        return self::SUCCESS;
    }
}