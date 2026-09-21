<?php

namespace App\Console\Commands;

use App\Services\LicenseClientService;
use Illuminate\Console\Command;

class LicenseSyncCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'license:sync {--force : Force sync even if bypass is enabled}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize local POS license state with central portal';

    /**
     * Execute the console command.
     */
    public function handle(LicenseClientService $licenseService): int
    {
        $this->info('Memulai sinkronisasi lisensi dengan server portal...');

        $result = $licenseService->sync();

        if (!$result['success']) {
            $this->error("Gagal sinkronisasi: {$result['message']}");
            return Command::FAILURE;
        }

        $data = $result['data'] ?? [];
        $this->info("Sinkronisasi berhasil!");
        $this->line("Status: " . ($data['status'] ?? '-'));
        $this->line("Tipe Langganan: " . ($data['subscription_type'] ?? '-'));
        $this->line("Kedaluwarsa: " . ($data['expires_at'] ?? 'Perpetual / Tidak Terbatas'));
        $this->line("Addon Aktif: " . implode(', ', $data['active_addons'] ?? []));

        return Command::SUCCESS;
    }
}
