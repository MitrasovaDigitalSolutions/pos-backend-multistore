<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use Illuminate\Console\Command;

class CleanupGlobalSettings extends Command
{
    protected $signature = 'settings:cleanup-global {--force}';
    protected $description = 'Delete duplicate per-store rows for global settings (app_name, app_logo_url)';

    public function handle(): int
    {
        $globalKeys = [AppSetting::APP_NAME, AppSetting::APP_LOGO_URL];

        $dupes = AppSetting::withoutGlobalScope('store')
            ->whereIn('key', $globalKeys)
            ->whereNotNull('store_uid')
            ->get();

        if ($dupes->isEmpty()) {
            $this->info('No duplicate rows found.');
            return self::SUCCESS;
        }

        $this->warn("Found {$dupes->count()} duplicate per-store rows:");
        foreach ($dupes as $d) {
            $this->line("  {$d->uid} | {$d->key} | store={$d->store_uid} | value=" . substr((string)$d->value, 0, 50));
        }

        if (!$this->option('force') && !$this->confirm('Delete these duplicate rows?')) {
            $this->info('Aborted.');
            return self::SUCCESS;
        }

        $deleted = AppSetting::withoutGlobalScope('store')
            ->whereIn('key', $globalKeys)
            ->whereNotNull('store_uid')
            ->delete();

        $this->info("Deleted {$deleted} duplicate rows.");

        // Ensure global rows exist
        foreach ($globalKeys as $key) {
            $exists = AppSetting::withoutGlobalScope('store')
                ->where('key', $key)
                ->whereNull('store_uid')
                ->exists();

            if (!$exists) {
                $defs = AppSetting::generalSettings();
                AppSetting::withoutGlobalScope('store')->create([
                    'key' => $key,
                    'store_uid' => null,
                    'value' => $defs[$key]['default'] ?? null,
                    'label' => $defs[$key]['label'] ?? null,
                    'description' => $defs[$key]['description'] ?? null,
                    'group_name' => $defs[$key]['group_name'] ?? 'general',
                    'value_type' => 'string',
                ]);
                $this->info("Created global row for {$key}.");
            }
        }

        return self::SUCCESS;
    }
}