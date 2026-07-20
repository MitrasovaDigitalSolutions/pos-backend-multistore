<?php

namespace App\Console\Commands;

use App\Models\GeneralLedger;
use App\Services\LedgerPostingService;
use Illuminate\Console\Command;

class LedgerLinkPending extends Command
{
    protected $signature = 'ledger:link-pending {--batch=500 : Max groups per iteration}';

    protected $description = 'Link all unlinked general_ledger rows by reference group';

    public function handle(LedgerPostingService $ledger): int
    {
        $total = GeneralLedger::whereNull('balance_reference_uid')->count();

        if ($total === 0) {
            $this->info('No pending entries to link.');
            return self::SUCCESS;
        }

        $batch = (int) $this->option('batch');
        $this->info("Linking {$total} pending entries (batch: {$batch} groups)...");

        $bar = $this->output->createProgressBar($total);
        $linked = 0;

        do {
            $count = $ledger->linkPending($batch);
            $linked += $count;
            $bar->advance($count);
        } while ($count > 0);

        $bar->finish();
        $this->newLine(2);

        $remaining = GeneralLedger::whereNull('balance_reference_uid')->count();
        $this->info("Linked {$linked} entries. {$remaining} still pending.");
        $this->warn('Run again after new entries are posted to link the rest.');

        return self::SUCCESS;
    }
}
