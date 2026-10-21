<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Creates and updates the database tables by itself: on the first request after an upload (or an update that adds
 * a migration) the missing migrations run. A marker file in storage/framework remembers that everything is up to
 * date, so ordinary requests pay one file read, not a database query.
 */
final class AutoMigrate
{
    /** Fails with a sentence the owner can act on (not a bare 500) when the host is not ready. */
    public static function checkEnvironment(?string $connection = null): void
    {
        foreach (['framework', 'logs', 'app'] as $dir) {
            $path = storage_path($dir);
            if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
                throw SetupException::storageNotWritable("storage/{$dir}");
            }
            if (! is_writable($path)) {
                throw SetupException::storageNotWritable("storage/{$dir}");
            }
        }
        $default = $connection ?? config('database.default');
        if ($connection === null && $default === 'sqlite' && app()->environment('production') && ! is_file((string) config('database.connections.sqlite.database'))) {
            throw SetupException::noDatabaseConfigured();
        }
        try {
            DB::connection($connection)->getPdo();
        } catch (Throwable $e) {
            Log::error('Database connection failed: '.$e->getMessage());
            throw SetupException::fromDatabase($e);
        }
    }

    public static function run(): void
    {
        self::checkEnvironment();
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
            try {
                Artisan::call('migrate', ['--force' => true]);
            } catch (Throwable $e) {
                Log::error('Automatic migration failed: '.$e->getMessage());
                throw SetupException::fromDatabase($e, whileMigrating: true);
            }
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
