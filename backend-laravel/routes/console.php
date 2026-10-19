<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Recurring work. Run `php artisan schedule:run` every minute from cron (or `php artisan schedule:work`
 * during development).
 */
Schedule::command('varagh:expire-orders')->everyMinute()->withoutOverlapping();
Schedule::command('varagh:reconcile-payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('varagh:purge')->dailyAt('03:30');
