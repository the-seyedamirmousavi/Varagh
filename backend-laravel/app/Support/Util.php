<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/** Small helpers shared by the services. */
final class Util
{
    /** Epoch milliseconds, the API's timestamp format. */
    public static function ms(?CarbonInterface $time): ?int
    {
        return $time === null ? null : (int) $time->getTimestampMs();
    }

    /** Drops null values: the API omits absent optional fields instead of sending nulls. */
    public static function compact(array $values): array
    {
        return array_filter($values, static fn ($v) => $v !== null);
    }

    public static function uuid(string $value): string
    {
        if (! Str::isUuid($value)) {
            throw ApiException::invalid('INVALID_ID', 'Invalid id');
        }

        return strtolower($value);
    }

    public static function clampPage(int $page): int
    {
        return max($page, 0);
    }

    public static function clampSize(int $size, int $max, int $min = 1): int
    {
        return min(max($size, $min), $max);
    }

    /** A paged list in the API's envelope. */
    public static function page(iterable $items, int $page, int $size, int $total): array
    {
        return [
            'items' => is_array($items) ? array_values($items) : iterator_to_array($items, false),
            'page' => $page,
            'size' => $size,
            'totalItems' => $total,
            'totalPages' => $size > 0 ? (int) ceil($total / $size) : 0,
        ];
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    public static function sha256Hex(string $value): string
    {
        return hash('sha256', $value);
    }
}
