<?php

namespace App\Console\Commands;

use App\Services\LedgerPostingService;
use Illuminate\Console\Command;

class StockTransferBackfillGl extends Command
{
    protected $signature = 'stock-transfer:backfill-gl';

    protected $description = 'Backfill general_ledger entries for stock transfer movements only (in-transit + loss)';

    public function handle(LedgerBackfill $backfill, LedgerPostingService $ledger): int
    {
        // ponytail: same logic as ledger:backfill's stock movement pass, scoped to
        // transfer movements — a quick incremental option that does NOT truncate GL.
        $backfill->backfillStockMovements($ledger);

        return self::SUCCESS;
    }
}
