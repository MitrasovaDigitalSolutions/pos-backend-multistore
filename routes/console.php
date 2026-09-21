<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('backup:clean')->cron('0 1,6,16 * * *');
Schedule::exec('php -d memory_limit=512M artisan backup:run')->cron('0 2,7,17 * * *');

// License daily synchronization with central portal
Schedule::command('license:sync')->dailyAt('03:00')->runInBackground();

