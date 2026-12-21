<?php

namespace App\Support;

final class SiteCovers
{
    public const WIDTHS = [160, 320, 480, 720];

    public static function prefix(string $url): string
    {
        $asset = parse_url($url);
        return 'media/covers/'.hash('sha256', 'webp-v1:'.$asset['path'].'?'.($asset['query'] ?? ''));
    }

    public static function sources(string $url): array
    {
        $prefix = self::prefix($url);
        $sources = [];
        foreach (self::WIDTHS as $width) {
            $file = "$prefix-$width.webp";
            if (is_file(public_path($file))) $sources[$width] = '/'.$file;
        }
        return $sources;
    }

    public static function small(string $url): string
    {
        $sources = self::sources($url);
        return $sources[320] ?? $sources[160] ?? $url;
    }
}
