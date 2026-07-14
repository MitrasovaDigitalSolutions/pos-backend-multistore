<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\ActivityLog;

class ActivityLogBackfillModule extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'activity-log:backfill-module';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfills module field for existing activity logs';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $count = 0;
        ActivityLog::whereNull('module')->orWhere('module', '')->chunkById(500, function ($rows) use (&$count) {
            foreach ($rows as $log) {
                $mods = ActivityLog::resolveModules($log->action, $log->model_type);
                $log->module = ',' . implode(',', $mods) . ',';
                if (method_exists($log, 'saveQuietly')) {
                    $log->saveQuietly();
                } else {
                    $log->save();
                }
                $count++;
            }
        });
        
        $this->info("Processed $count activity logs.");
        return 0;
    }
}
