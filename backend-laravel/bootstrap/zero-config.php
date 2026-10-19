<?php

/*
 * "Upload it and give it a database": the server needs nothing but a database login in .env.
 *
 *  - Secrets (APP_KEY, VARAGH_JWT_SECRET, VARAGH_SMS_PEPPER) are generated on the first request and kept in
 *    storage/app/secrets.json, unless .env already has them. Keep that file: tokens and sessions depend on it.
 *  - DB_CONNECTION defaults to mysql when a DB_USERNAME is given; DB_DATABASE defaults to the user name.
 *  - Tables are created by AppServiceProvider (AutoMigrate), the first administrator is created in the panel,
 *    VARAGH_PUBLIC_BASE_URL falls back to the address of the request, and a built-in scheduler replaces cron.
 *
 * Runs before the framework boots, so it only sets environment variables (the loader never overrides them).
 */
(static function (): void {
    $base = dirname(__DIR__);

    // What .env already says (without loading the framework).
    $dot = [];
    if (is_file($base.'/.env')) {
        foreach (file($base.'/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if ($line[0] !== '#' && preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
                $dot[$m[1]] = trim($m[2], " \t\"'");
            }
        }
    }
    $has = static fn (string $key): bool => (getenv($key) !== false && getenv($key) !== '') || (($dot[$key] ?? '') !== '');
    $set = static function (string $key, string $value): void {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    };

    // Secrets that must exist and stay the same between requests.
    $wanted = array_values(array_filter(['APP_KEY', 'VARAGH_JWT_SECRET', 'VARAGH_SMS_PEPPER'], fn ($k) => ! $has($k)));
    if ($wanted !== []) {
        $file = $base.'/storage/app/secrets.json';
        $stored = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $changed = false;
        foreach ($wanted as $key) {
            if (empty($stored[$key])) {
                $stored[$key] = $key === 'APP_KEY' ? 'base64:'.base64_encode(random_bytes(32)) : bin2hex(random_bytes(32));
                $changed = true;
            }
            $set($key, $stored[$key]);
        }
        if ($changed) {
            if (! is_dir(dirname($file))) {
                @mkdir(dirname($file), 0775, true);
            }
            @file_put_contents($file, json_encode($stored, JSON_PRETTY_PRINT), LOCK_EX);
            @chmod($file, 0600);
        }
    }

    // Database: "mysql" as soon as a user name is given; the database is named like the user unless said otherwise.
    if ($has('DB_USERNAME')) {
        if (! $has('DB_CONNECTION')) {
            $set('DB_CONNECTION', 'mysql');
        }
        if (! $has('DB_DATABASE')) {
            $set('DB_DATABASE', getenv('DB_USERNAME') !== false && getenv('DB_USERNAME') !== '' ? (string) getenv('DB_USERNAME') : $dot['DB_USERNAME']);
        }
    }
})();
