<?php

namespace App\Support;

/** Absolute URLs of public resources, built from VARAGH_PUBLIC_BASE_URL. */
final class PublicUrls
{
    public static function api(string $path): string
    {
        return self::base().'/v1'.$path;
    }

    /** VARAGH_PUBLIC_BASE_URL, or the address this request came in on. */
    public static function base(): string
    {
        $configured = rtrim((string) config('varagh.public_base_url'), '/');
        if ($configured !== '') {
            return $configured;
        }

        return app()->bound('request') ? rtrim(request()->getSchemeAndHttpHost().request()->getBasePath(), '/') : '';
    }

    public static function cover(string $bookId, int $version): string
    {
        return self::api("/books/{$bookId}/cover?v={$version}&coverRevision=1");
    }

    public static function editionCover(string $bookId, string $language, string $sha256): string
    {
        return self::api("/books/{$bookId}/cover?language=".rawurlencode($language)."&v={$sha256}");
    }

    public static function poster(string $bookId, string $language, int $version): string
    {
        return self::api("/books/{$bookId}/posters/{$language}?v={$version}");
    }

    public static function avatar(string $userId): string
    {
        return self::api("/users/{$userId}/avatar");
    }
}
