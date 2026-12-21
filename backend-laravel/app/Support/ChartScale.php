<?php

namespace App\Support;

/**
 * The numbers behind the panel's bar charts: a "nice" axis (0, 50, 100, 150 rather than 0..137) so bars of different
 * charts can be compared by their axis, and the change of the latest half of the period against the half before it.
 */
final class ChartScale
{
    /**
     * Axis ticks from 0 up to the first round value at or above [max], with 3 to 5 steps. All ints: the panel counts things.
     *
     * @return list<int>
     */
    public static function ticks(float $max, int $steps = 4): array
    {
        if ($max <= 0) {
            return [0, 1];
        }
        $raw = $max / max(1, $steps);
        $exp = 10 ** floor(log10($raw));
        $f = $raw / $exp;
        $step = max(1, (int) round(($f <= 1 ? 1 : ($f <= 2 ? 2 : ($f <= 2.5 ? 2.5 : ($f <= 5 ? 5 : 10)))) * $exp));
        $top = (int) (ceil($max / $step) * $step);
        $ticks = [];
        for ($v = 0; $v <= $top; $v += $step) {
            $ticks[] = $v;
        }

        return $ticks;
    }

    /**
     * The latest half of [values] against the half before it, as a percentage (null when there is nothing to compare).
     *
     * @param  list<int|float>  $values  oldest first
     * @return array{recent: int, before: int, percent: ?int, days: int}
     */
    public static function trend(array $values): array
    {
        $values = array_values(array_map('floatval', $values));
        $half = intdiv(count($values), 2);
        $recent = (int) array_sum(array_slice($values, -$half ?: count($values)));
        $before = (int) array_sum(array_slice($values, -2 * $half, $half));
        $percent = $half > 0 && $before > 0 ? (int) round(($recent - $before) / $before * 100) : null;

        return ['recent' => $recent, 'before' => $before, 'percent' => $percent, 'days' => $half];
    }

    /** Short numbers for axis labels: 950, 1.2k, 15k, 2.3M. */
    public static function short(int|float $value): string
    {
        $v = abs($value);
        $sign = $value < 0 ? '-' : '';
        if ($v >= 1_000_000) {
            return $sign.rtrim(rtrim(number_format($v / 1_000_000, 1), '0'), '.').'M';
        }
        if ($v >= 10_000) {
            return $sign.round($v / 1000).'k';
        }
        if ($v >= 1000) {
            return $sign.rtrim(rtrim(number_format($v / 1000, 1), '0'), '.').'k';
        }

        return $sign.(string) round($v);
    }
}
