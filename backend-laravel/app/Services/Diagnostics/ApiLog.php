<?php

namespace App\Services\Diagnostics;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The API request log (config varagh.diagnostics.api_log: all, errors or off), read in the panel's «لاگ درخواست‌ها».
 * It is for finding out why something fails on the host: an upload the host's PHP dropped, a rejected request, a slow
 * one. Never stored: tokens, passwords, cookies, request or response bodies, query values.
 */
class ApiLog
{
    /** Records [$request] and how it ended; never throws (a missing table or a full disk must not break the API). */
    public static function record(Request $request, Response $response, float $startedAt): void
    {
        $mode = strtolower((string) config('varagh.diagnostics.api_log', 'all'));
        $status = $response->getStatusCode();
        if ($mode === 'off' || ($mode === 'errors' && $status < 400)) {
            return;
        }
        try {
            [$code, $message] = self::error($response);
            $detail = self::detail($request);
            DB::table('api_logs')->insert([
                'created_at' => Carbon::now(),
                'method' => $request->getMethod(),
                'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 255),
                'status' => $status,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'user_id' => $request->attributes->get('auth_user_id'),
                'install_id' => self::installId($request),
                'ip' => $request->ip(),
                'client' => mb_substr((string) $request->userAgent(), 0, 120) ?: null,
                'error_code' => $code,
                'error_message' => $message,
                'detail' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            if ($status >= 400) {
                Log::info("API {$request->getMethod()} /{$request->path()} -> {$status}".($code ? " {$code}" : '').($message ? ": {$message}" : ''), $detail);
            }
        } catch (Throwable) {
            // logging is best effort
        }
    }

    /** The newest rows, filtered (the log tool's own calls left out). @return list<object> */
    /** [$withRenewals] false leaves out the routine 401s of an expired token that the app renews and retries (TOKEN_EXPIRED). */
    public static function recent(bool $errorsOnly, string $path, int $limit = 200, bool $withRenewals = true): array
    {
        $q = DB::table('api_logs')->where('path', '!=', '/v1/mcp')->orderByDesc('id')->limit($limit);
        if ($errorsOnly) {
            $q->where('status', '>=', 400);
        }
        if (! $withRenewals) {
            $q->where(fn ($w) => $w->whereNull('error_code')->orWhere('error_code', '!=', 'TOKEN_EXPIRED'));
        }
        if (trim($path) !== '') {
            $q->where('path', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($path)).'%');
        }

        return $q->get()->all();
    }

    /** This host's PHP limits for uploads, and whether its temporary folder can be written. */
    public static function phpLimits(): array
    {
        $tmp = ini_get('upload_tmp_dir') ?: sys_get_temp_dir();

        return [
            'upload_max_filesize' => ini_get('upload_max_filesize'), 'post_max_size' => ini_get('post_max_size'),
            'max_file_uploads' => ini_get('max_file_uploads'), 'file_uploads' => ini_get('file_uploads'),
            'memory_limit' => ini_get('memory_limit'), 'max_execution_time' => ini_get('max_execution_time'),
            'upload_tmp_dir' => $tmp, 'tmp_writable' => is_writable($tmp),
        ] + self::tempFileCheck();
    }

    /**
     * Can PHP really make a temporary file? A request body over 16 KB is kept in one before the code runs, so when this
     * fails every bigger request (uploads, long JSON) arrives empty. Also the settings that decide where it goes.
     */
    public static function tempFileCheck(): array
    {
        $error = null;
        set_error_handler(function (int $no, string $message) use (&$error) {
            $error = $message;

            return true;
        });
        try {
            // the same kind of stream PHP keeps a request body in, forced onto disk
            $stream = fopen('php://temp/maxmemory:0', 'w+');
            $written = $stream ? fwrite($stream, str_repeat('x', 65536)) : false;
            $ok = $stream !== false && $written === 65536 && rewind($stream) && strlen((string) fread($stream, 65536)) === 65536;
            if ($stream) {
                fclose($stream);
            }
            $named = tempnam(sys_get_temp_dir(), 'vrg');
            if ($named !== false) {
                @unlink($named);
            }
        } finally {
            restore_error_handler();
        }
        $free = @disk_free_space(sys_get_temp_dir());

        return [
            'temp_file_ok' => $ok, 'tempnam_ok' => $named !== false, 'temp_error' => $error,
            'sys_temp_dir' => ini_get('sys_temp_dir') ?: null, 'env_TMPDIR' => getenv('TMPDIR') ?: null,
            'open_basedir' => ini_get('open_basedir') ?: null, 'sapi' => PHP_SAPI,
            'tmp_free_mb' => $free === false ? null : (int) ($free / 1048576),
        ];
    }

    /** Rows older than the retention period; returns how many went. */
    public static function purge(): int
    {
        $days = max(1, (int) config('varagh.diagnostics.api_log_days', 14));

        return DB::table('api_logs')->where('created_at', '<', Carbon::now()->subDays($days))->delete();
    }

    /** The JSON error body's code and message ({message, code}), if the answer is an error. */
    private static function error(Response $response): array
    {
        if ($response->getStatusCode() < 400) {
            return [null, null];
        }
        $body = json_decode((string) $response->getContent(), true);
        if (! is_array($body)) {
            return [null, null];
        }
        $message = isset($body['message']) && is_string($body['message']) ? mb_substr($body['message'], 0, 300) : null;
        // a validation error names the fields that failed
        if (isset($body['errors']) && is_array($body['errors'])) {
            $message = mb_substr(($message ?? '').' ['.implode(', ', array_keys($body['errors'])).']', 0, 300);
        }

        return [isset($body['code']) && is_string($body['code']) ? mb_substr($body['code'], 0, 64) : null, $message];
    }

    /** What helps explain a failure: the body's type and size, query names, and for uploads the files and PHP's limits. */
    private static function detail(Request $request): array
    {
        $d = [];
        $type = (string) $request->headers->get('Content-Type', '');
        if ($type !== '') {
            $d['contentType'] = trim(explode(';', $type)[0]);
        }
        $length = $request->headers->get('Content-Length');
        if ($length !== null && $length !== '0') {
            $d['contentLength'] = (int) $length;
        }
        if ($request->query->count() > 0) {
            $d['query'] = array_keys($request->query->all()); // names only: values may be secrets
        }
        if (str_starts_with(strtolower($type), 'multipart/')) {
            $files = [];
            foreach ($request->allFiles() as $field => $file) {
                foreach (is_array($file) ? $file : [$file] as $f) {
                    if ($f instanceof UploadedFile) {
                        $files[] = [
                            'field' => $field, 'name' => mb_substr($f->getClientOriginalName(), 0, 80), 'size' => $f->getSize() ?: 0,
                            'error' => $f->getError(), 'errorText' => $f->getError() === UPLOAD_ERR_OK ? null : $f->getErrorMessage(),
                        ];
                    }
                }
            }
            $d['files'] = $files;
            $d['fields'] = array_keys($request->request->all());
            // PHP throws the whole body away when it is larger than post_max_size: no fields and no files arrive
            if ($files === [] && $d['fields'] === [] && (int) $length > 0) {
                $d['bodyDropped'] = 'The body arrived empty: larger than post_max_size, or the host stopped it';
            }
            $d['php'] = self::phpLimits();
        }

        return $d;
    }

    private static function installId(Request $request): ?string
    {
        $id = (string) $request->headers->get('X-Install-Id', '');

        return preg_match('/^[0-9a-fA-F-]{8,36}$/', $id) ? strtolower($id) : null;
    }
}
