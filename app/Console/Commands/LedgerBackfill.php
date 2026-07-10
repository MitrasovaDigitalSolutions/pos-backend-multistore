<?php

namespace App\Console\Commands;

use App\Models\Expense;
use App\Models\GeneralLedger;
use App\Models\Sale;
use App\Models\StockReceiving;
use App\Models\SupplierPayment;
use App\Services\LedgerPostingService;
use Illuminate\Console\Command;

class LedgerBackfill extends Command
{
    protected $signature = 'ledger:backfill';

    protected $description = 'Backfill general_ledger from historical operational transactions';

    public function handle(LedgerPostingService $ledger): int
    {
        $this->info('Clearing existing general_ledger...');
        GeneralLedger::query()->delete();

        $this->info('Backfilling sales...');
        Sale::with('items')->chunkById(500, function ($rows) use ($ledger) {
            $lines = [];
            foreach ($rows as $sale) {
                $lines = array_merge($lines, $ledger->saleLines($sale));
            }
            $ledger->insertLines($lines);
        });

        $this->info('Backfilling stock receivings...');
        StockReceiving::chunkById(500, function ($rows) use ($ledger) {
            $lines = [];
            foreach ($rows as $receiving) {
                $lines = array_merge($lines, $ledger->stockReceivingLines($receiving));
            }
            $ledger->insertLines($lines);
        });

        $this->info('Backfilling supplier payments...');
        SupplierPayment::chunkById(500, function ($rows) use ($ledger) {
            $lines = [];
            foreach ($rows as $payment) {
                $lines = array_merge($lines, $ledger->supplierPaymentLines($payment));
            }
            $ledger->insertLines($lines);
        });

        $this->info('Backfilling expenses...');
        Expense::chunkById(500, function ($rows) use ($ledger) {
            $lines = [];
            foreach ($rows as $expense) {
                $lines = array_merge($lines, $ledger->expenseLines($expense));
            }
            $ledger->insertLines($lines);
        });

        $count = GeneralLedger::count();
        $this->info("Done. general_ledger rows: {$count}");

        return self::SUCCESS;
    }
}
