<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
 * Recurring work. Run `php artisan schedule:run` every minute from cron (or `php artisan schedule:work`
 * during development); without cron the server runs it itself after requests (RunScheduleWithoutCron).
 *
 * Each job is a callback that calls its command in this same PHP process. Schedule::command() would start a
 * separate process with proc_open, which many shared hosts disable ("The Process class relies on proc_open").
 */
Schedule::call(fn () => Artisan::call('varagh:expire-orders'))->name('varagh:expire-orders')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => Artisan::call('varagh:reconcile-payments'))->name('varagh:reconcile-payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(fn () => app(\App\Services\Accounting\AccountingService::class)->closePastMonths())->name('varagh:accounting')->hourly()->withoutOverlapping();
Schedule::call(fn () => Artisan::call('varagh:purge'))->name('varagh:purge')->dailyAt('03:30');
// «چرا رفتند؟»: the last session of each phone that went away is written down before the request log forgets it
Schedule::call(fn () => app(\App\Services\Analytics\ChurnAnalysis::class)->refresh())->name('varagh:churn')->hourly()->withoutOverlapping();
// creators hear what listeners did (likes, comments, milestones): one gathered notification at most every few hours
Schedule::call(fn () => app(\App\Services\Voices\CreatorActivityService::class)->pushDigests())->name('varagh:creator-digests')->everyThirtyMinutes()->withoutOverlapping();

Schedule::call(function () {
    $rows = \Illuminate\Support\Facades\DB::table('book_preparation_requests')->whereNotNull('completed_at')
        ->whereNull('notified_at')->orderBy('completed_at')->limit(100)->get();
    foreach ($rows as $row) {
        \Illuminate\Support\Facades\DB::transaction(function () use ($row) {
            $request = \Illuminate\Support\Facades\DB::table('book_preparation_requests')->where('entry_id', $row->entry_id)
                ->where('language', $row->language)->where('target_edition', $row->target_edition)->whereNull('notified_at');
            if (!$request->lockForUpdate()->first()) return;
            $entry = \App\Models\LibraryEntry::find($row->entry_id);
            $book = $entry ? \App\Models\Book::find($entry->book_id) : null;
            if ($book) app(\App\Services\Notifications\PushService::class)->sendToUser($entry->user_id,
                'کتاب شما آماده مطالعه است', 'نسخهٔ '.\App\Support\Languages::name($row->language).' کتاب «'.$book->title.'» آماده شد.', bookId: $book->id);
            $request->update(['notified_at' => now()]);
        }, 3);
    }
})->name('varagh:preparation-notifications')->everyMinute()->withoutOverlapping();

// Sample data for trying the app on a development server: php artisan varagh:demo-data --fresh
Artisan::command('varagh:demo-data {--fresh : remove earlier demo data first}', function () {
    app(\App\Services\Demo\DemoDataService::class)->seed((bool) $this->option('fresh'), fn (string $line) => $this->info('• '.$line));
})->purpose('Fill a development database with sample creators, recordings, listeners, payments and earnings');

Schedule::call(fn () => app(\App\Services\Storage\StudioMediaMigration::class)->run())->name('varagh:studio-media')->everyMinute()->withoutOverlapping();

// Use the host cron for image work, never the request termination scheduler.
if (app()->runningInConsole()) {
    Schedule::call(fn () => Artisan::call('varagh:site-covers', ['--limit'=>100]))
        ->name('varagh:site-covers')->everyFifteenMinutes()->withoutOverlapping(60);
}

Artisan::command('varagh:site-conversion {day}', function () {
    $rows = \Illuminate\Support\Facades\DB::table('site_metrics')->where('day',$this->argument('day'))
        ->get()->groupBy('source');
    foreach ($rows as $source => $events) {
        $counts = $events->pluck('hits','event');
        $visits = $counts['visitors'] ?? 0;
        $clicks = $counts['download_visitors'] ?? 0;
        $this->line($source.' '.$clicks.'/'.$visits.' '.($visits ? round(100*$clicks/$visits,2).'%' : 'N/A'));
    }
});
