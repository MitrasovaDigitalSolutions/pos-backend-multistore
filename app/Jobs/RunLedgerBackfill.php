<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

// ponytail: runs ledger:backfill off the HTTP request so the admin UI never times out.
// Status is a single global flag in Cache (file driver) — no DB table needed for one global job.
class RunLedgerBackfill implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cache::put('ledger:backfill:status', [
            'status' => 'running',
            'started_at' => now()->toDateTimeString(),
        ], now()->addHours(2));

        Artisan::call('ledger:backfill');

        $output = Artisan::output();
        $rows = null;
        if (preg_match('/general_ledger rows:\s*(\d+)/', $output, $m)) {
            $rows = (int) $m[1];
        }

        Cache::put('ledger:backfill:status', [
            'status' => 'completed',
            'finished_at' => now()->toDateTimeString(),
            'rows' => $rows,
            'output' => $output,
        ], now()->addHours(2));
    }

    public function failed(Throwable $e): void
    {
        Cache::put('ledger:backfill:status', [
            'status' => 'failed',
            'finished_at' => now()->toDateTimeString(),
            'message' => Str::limit($e->getMessage(), 1000),
        ], now()->addHours(2));
    }
}
