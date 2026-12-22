<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run by cron every minute: * * * * * php /path/to/artisan schedule:run (see README, "Backups").
Schedule::command('backup:clean')->dailyAt('01:15')->onOneServer()->withoutOverlapping();
Schedule::command('backup:run')->dailyAt('01:30')->onOneServer()->withoutOverlapping();
Schedule::command('uploads:prune')->dailyAt('02:00')->onOneServer();
