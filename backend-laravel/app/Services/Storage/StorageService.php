<?php

namespace App\Services\Storage;

use App\Support\ApiException;
use RuntimeException;

/**
 * Binary storage on the local disk, separate from the relational database. Callers only ever see opaque
 * keys ("pdf/<uuid>"); server paths and permanent public URLs are never exposed. Uploads are two-phase so
 * content can be validated before it becomes visible: stage() streams the bytes to a temporary file
 * (bounded size, hashed on the fly), then commit() gives it a key or discard() removes it.
 */
class StorageService
{
    private const NAMESPACES = ['pdf', 'audio', 'cover', 'avatar', 'poster', 'voice', 'payout'];

    private const HEAD_BYTES = 1024;

    private string $root;

    public function __construct()
    {
        $configured = (string) config('varagh.storage.root');
        if (! is_dir($configured)) {
            mkdir($configured, 0775, true);
        }
        $this->root = rtrim((string) realpath($configured), '\\/');
        if (! is_dir($this->root.DIRECTORY_SEPARATOR.'.tmp')) {
            mkdir($this->root.DIRECTORY_SEPARATOR.'.tmp', 0775, true);
        }
    }

    /**
     * Streams [$source] (a path or stream) to temporary storage, enforcing [$maxBytes].
     *
     * @param  string|resource  $source
     * @return array{file: string, sizeBytes: int, sha256: string, head: string}
     */
    public function stage($source, int $maxBytes): array
    {
        $in = is_string($source) ? fopen($source, 'rb') : $source;
        if (! is_resource($in)) {
            throw new RuntimeException('Cannot read the upload');
        }
        $tmp = $this->root.DIRECTORY_SEPARATOR.'.tmp'.DIRECTORY_SEPARATOR.'upload-'.bin2hex(random_bytes(8)).'.part';
        $out = fopen($tmp, 'wb');
        $hash = hash_init('sha256');
        $total = 0;
        $head = '';
        try {
            while (! feof($in)) {
                $chunk = fread($in, 64 * 1024);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $total += strlen($chunk);
                if ($total > $maxBytes) {
                    throw new TooLargeException($maxBytes);
                }
                if (strlen($head) < self::HEAD_BYTES) {
                    $head .= substr($chunk, 0, self::HEAD_BYTES - strlen($head));
                }
                hash_update($hash, $chunk);
                fwrite($out, $chunk);
            }
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($tmp);
            throw $e;
        } finally {
            if (is_string($source)) {
                fclose($in);
            }
        }
        fclose($out);

        return ['file' => $tmp, 'sizeBytes' => $total, 'sha256' => hash_final($hash), 'head' => $head];
    }

    /** Moves staged bytes into [$namespace] and returns the opaque key. */
    public function commit(array $staged, string $namespace): string
    {
        if (! in_array($namespace, self::NAMESPACES, true)) {
            throw new \InvalidArgumentException('Unknown namespace');
        }
        $key = $namespace.'/'.self::uuid();
        $target = $this->resolve($key);
        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        if (! rename($staged['file'], $target)) {
            throw new RuntimeException('Could not store the file');
        }

        return $key;
    }

    public function discard(array $staged): void
    {
        @unlink($staged['file']);
    }

    /** Absolute path of a stored object (it must exist). */
    public function path(string $key): string
    {
        $path = $this->resolve($key);
        if (! is_file($path)) {
            throw new RuntimeException('Stored object is missing: '.$key);
        }

        return $path;
    }

    public function delete(string $key): void
    {
        if (! str_starts_with($key, 'studio-files/')) {
            @unlink($this->resolve($key));
        }
    }

    /** Keys are validated against a strict pattern and the result must stay inside the root. */
    private function resolve(string $key): string
    {
        if (preg_match('~^studio-files/[0-9a-f-]{36}/[0-9]{1,5}/[A-Za-z0-9-]{2,8}/(?:book\.pdf|(?:cover|poster)\.(?:png|jpg|webp))/[a-f0-9]{64}$~D', $key)) {
            return \Illuminate\Support\Facades\Storage::disk('local')->path($key);
        }
        if (! preg_match('/^([a-z]{3,10})\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/', $key)) {
            throw new \InvalidArgumentException('Invalid storage key');
        }

        return $this->root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $key);
    }

    private static function uuid(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }
}
