<?php

namespace App\Services\Admin;

/**
 * Best-effort facts about a PDF without a PDF library: title and author from the document information
 * dictionary, and a page count. Good enough to pre-fill a draft the admin will review; every value may be null.
 */
final class PdfInfo
{
    /** @return array{title: ?string, author: ?string, pages: ?int} */
    public static function read(string $path): array
    {
        $size = (int) filesize($path);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ['title' => null, 'author' => null, 'pages' => null];
        }
        $window = 262144;
        $head = (string) fread($handle, $window);
        $tail = '';
        if ($size > $window) {
            fseek($handle, max(0, $size - $window));
            $tail = (string) fread($handle, $window);
        }
        $meta = $head."\n".$tail;

        // Page count: the largest /Count of a page tree, or the number of /Type /Page objects, whichever is bigger.
        $pages = 0;
        rewind($handle);
        $carry = '';
        while (! feof($handle)) {
            $chunk = $carry.(string) fread($handle, 1048576);
            if (preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $chunk, $m)) {
                $pages += count($m[0]);
            }
            $carry = substr($chunk, -20);
            if (preg_match_all('#/Count\s+(\d+)#', $chunk, $c)) {
                $pages = max($pages, (int) max($c[1]));
            }
        }
        fclose($handle);

        return [
            'title' => self::field($meta, 'Title'),
            'author' => self::field($meta, 'Author'),
            'pages' => $pages > 0 ? $pages : null,
        ];
    }

    private static function field(string $data, string $key): ?string
    {
        if (preg_match('#/'.$key.'\s*<([0-9A-Fa-f\s]+)>#', $data, $m)) {
            return self::clean(self::decode((string) hex2bin(preg_replace('/\s+/', '', $m[1]))));
        }
        if (preg_match('#/'.$key.'\s*\(((?:\\\\.|[^\\\\)])*)\)#s', $data, $m)) {
            $raw = preg_replace_callback('#\\\\([0-7]{1,3}|.)#s', function ($x) {
                $c = $x[1];
                if (ctype_digit($c)) {
                    return chr(octdec($c) & 0xFF);
                }

                return ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C"][$c] ?? $c;
            }, $m[1]);

            return self::clean(self::decode($raw));
        }

        return null;
    }

    private static function decode(string $raw): string
    {
        if (str_starts_with($raw, "\xFE\xFF")) {
            return (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            return substr($raw, 3);
        }

        return mb_check_encoding($raw, 'UTF-8') ? $raw : (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    private static function clean(string $s): ?string
    {
        $s = trim(preg_replace('/[\x00-\x1F]+/u', ' ', $s) ?? '');

        return $s === '' || mb_strlen($s) > 300 ? null : $s;
    }
}
