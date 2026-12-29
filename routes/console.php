<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/*
|--------------------------------------------------------------------------
| Scheduled backups
|--------------------------------------------------------------------------
| spatie/laravel-backup. Configured in config/backup.php.
|
| Two jobs, deliberately split across two disks so retention stays correct:
|   - the MySQL dump        -> storage/app/backups
|   - uploaded evidence     -> storage/app/backups-files
|
| These entries only fire if a single system cron runs `php artisan schedule:run`
| every minute.
*/
Schedule::command('backup:run --only-db --only-to-disk=backups')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('backup:run --only-files --only-to-disk=backups-files')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('backup:clean')->dailyAt('01:30')->withoutOverlapping();
Schedule::command('backup:monitor')->dailyAt('06:00')->withoutOverlapping();
