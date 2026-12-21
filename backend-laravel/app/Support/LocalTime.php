<?php

namespace App\Support;

/** Varagh's clock: days, weeks and months are counted in Tehran time (config varagh.analytics.timezone). */
final class LocalTime
{
    public static function zone(): string
    {
        return (string) config('varagh.analytics.timezone', 'Asia/Tehran');
    }
}
