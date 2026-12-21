<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Big files in small pieces, for hosts whose PHP refuses uploads (a low upload_max_filesize, or a temporary
 * directory PHP cannot write to). The panel sends each piece as a raw request body (no multipart, so PHP's
 * upload machinery is never used) and the pieces are joined under storage/app/chunks. When the form is then
 * submitted with "<field>__upload" = token, [AssembleChunkedUploads] turns the token back into an UploadedFile,
 * so every controller and service keeps working unchanged.
 */
final class ChunkedUploads
{
    public const MAX_CHUNK_BYTES = 4 * 1024 * 1024;

    private const STALE_SECONDS = 86400;

    public static function dir(): string
    {
        $dir = storage_path('app/chunks');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public static function validToken(?string $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token) === 1;
    }

    /**
     * Appends piece [$index] of [$total] (read from [$body]) to the file of [$token]. A piece that already arrived
     * (a retry) is accepted again without writing it twice. Returns how many pieces the server now has.
     *
     * @param  resource  $body
     */
    public static function append(string $token, int $index, int $total, string $name, $body, int $maxBytes): int
    {
        if (! self::validToken($token) || $total < 1 || $total > 100000 || $index < 0 || $index >= $total) {
            throw ApiException::invalid('BAD_CHUNK', 'Malformed upload piece');
        }
        $dir = self::dir();
        $part = "{$dir}/{$token}.part";
        $metaFile = "{$dir}/{$token}.json";
        $meta = is_file($metaFile) ? (json_decode((string) file_get_contents($metaFile), true) ?: []) : [];
        $received = (int) ($meta['received'] ?? 0);
        if ($index < $received) {
            return $received; // a retry of a piece we already have
        }
        if ($index > $received) {
            throw ApiException::conflict('CHUNK_OUT_OF_ORDER', "Expected piece {$received}");
        }
        $out = fopen($part, $index === 0 ? 'wb' : 'ab');
        if ($out === false) {
            throw new ApiException(500, 'UPLOAD_FAILED', 'storage/app/chunks is not writable');
        }
        $written = stream_copy_to_stream($body, $out, self::MAX_CHUNK_BYTES + 1);
        fclose($out);
        if ($written === false || $written > self::MAX_CHUNK_BYTES) {
            @unlink($part);
            throw ApiException::invalid('BAD_CHUNK', 'Upload piece too large');
        }
        clearstatcache(true, $part);
        if (filesize($part) > $maxBytes) {
            self::discard($token);
            throw new ApiException(413, 'FILE_TOO_LARGE', 'The file exceeds the limit of '.intdiv($maxBytes, 1024 * 1024).' MB');
        }
        $meta = ['name' => self::cleanName($name), 'received' => $index + 1, 'total' => $total, 'complete' => $index + 1 === $total];
        file_put_contents($metaFile, json_encode($meta), LOCK_EX);
        if ($index === 0) {
            self::pruneStale();
        }

        return $index + 1;
    }

    /** The finished upload of [$token] as an UploadedFile, or null if it is unknown or incomplete. */
    public static function file(?string $token): ?UploadedFile
    {
        if (! self::validToken($token)) {
            return null;
        }
        $dir = self::dir();
        $meta = is_file("{$dir}/{$token}.json") ? (json_decode((string) file_get_contents("{$dir}/{$token}.json"), true) ?: []) : [];
        if (empty($meta['complete']) || ! is_file("{$dir}/{$token}.part")) {
            return null;
        }

        // "test" mode: the file did not arrive through PHP's upload machinery, so is_uploaded_file() must not be asked.
        return new UploadedFile("{$dir}/{$token}.part", (string) ($meta['name'] ?? 'upload'), null, UPLOAD_ERR_OK, true);
    }

    public static function discard(string $token): void
    {
        if (self::validToken($token)) {
            @unlink(self::dir()."/{$token}.part");
            @unlink(self::dir()."/{$token}.json");
        }
    }

    private static function cleanName(string $name): string
    {
        $name = trim(str_replace(['/', '\\', "\0"], '', $name));

        return mb_substr($name === '' ? 'upload' : $name, 0, 200);
    }

    /** Uploads abandoned for a day are removed. */
    private static function pruneStale(): void
    {
        foreach (glob(self::dir().'/*.{part,json}', GLOB_BRACE) ?: [] as $f) {
            if (time() - (int) @filemtime($f) > self::STALE_SECONDS) {
                @unlink($f);
            }
        }
    }
}
