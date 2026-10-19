<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Creates and updates the database tables by itself: on the first request after an upload (or an update that adds
 * a migration) the missing migrations run. A marker file in storage/framework remembers that everything is up to
 * date, so ordinary requests pay one file read, not a database query.
 */
final class AutoMigrate
{
    public static function run(): void
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        $names = array_map(fn ($f) => basename($f, '.php'), $files);
        sort($names);
        $signature = md5(implode('|', $names).'|'.DB::getDriverName().'|'.(string) config('database.connections.'.config('database.default').'.database'));
        $marker = storage_path('framework/migrated.txt');
        if (is_file($marker) && trim((string) @file_get_contents($marker)) === $signature) {
            return;
        }

        $lock = fopen(storage_path('framework/migrate.lock'), 'c');
        try {
            if ($lock !== false) {
                flock($lock, LOCK_EX); // a second request waits here and then finds nothing left to do
            }
            if (is_file($marker) && trim((string) @file_get_contents($marker)) === $signature) {
                return;
            }
            Artisan::call('migrate', ['--force' => true]);
            Log::info('Database migrated automatically: '.trim(Artisan::output()));
            @file_put_contents($marker, $signature, LOCK_EX);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
