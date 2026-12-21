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

    // A line Laravel cannot read (e.g. "DB_HOST=127.0.0.1   (note)") makes it print to the console and exit: in a
    // browser, an empty 500 on every page. Check first and name the line instead.
    if (PHP_SAPI !== 'cli' && is_file($base.'/.env') && class_exists(\Dotenv\Parser\Parser::class)) {
        $lines = file($base.'/.env', FILE_IGNORE_NEW_LINES) ?: [];
        try {
            (new \Dotenv\Parser\Parser())->parse(implode("\n", $lines));
        } catch (\Dotenv\Exception\InvalidFileException $e) {
            $bad = '';
            foreach ($lines as $i => $line) {
                try {
                    (new \Dotenv\Parser\Parser())->parse($line);
                } catch (\Dotenv\Exception\InvalidFileException) {
                    $name = preg_match('/^\s*([A-Za-z0-9_]+)\s*=/', $line, $m) ? $m[1] : '';
                    $bad = 'خط '.($i + 1).($name !== '' ? ' («'.$name.'»)' : '');
                    break;
                }
            }
            http_response_code(503);
            header('Content-Type: text/html; charset=UTF-8');
            echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راه‌اندازی ورق</title></head>'
                .'<body style="font:16px/1.9 Tahoma,sans-serif;max-width:620px;margin:12vh auto;padding:0 20px;color:#2b2b2b"><h1 style="font-size:22px">سرور هنوز آماده نیست</h1>'
                .'<p>فایل <code>.env</code> قابل خواندن نیست'.($bad !== '' ? ': '.htmlspecialchars($bad) : '').'.</p>'
                .'<p>هر خط باید فقط <code>نام=مقدار</code> باشد، بدون توضیح در ادامهٔ همان خط. اگر مقدار (مثلاً رمز) فاصله یا # دارد، آن را داخل "" بگذارید.</p>'
                .'<p style="color:#8a8a8a;font-size:14px">پس از اصلاح، همین صفحه را دوباره باز کنید.</p></body></html>';
            exit;
        }
    }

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
