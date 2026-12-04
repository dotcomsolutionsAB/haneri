<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('carts:remind-abandoned')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('orders:cancel-stale')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('shipments:sync-status')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('shipments:send-installation')->everyFifteenMinutes()->withoutOverlapping();
