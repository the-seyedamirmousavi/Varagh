<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ReadingReturn
{
    private const LOOKBACK_DAYS = 14;
    private const MAX_WEIGHT = 2.0;

    public static function report(int $days): array
    {
        $today = CarbonImmutable::today(AnalyticsReading::timezone());
        $first = $today->subDays($days);
        $history = $first->subDays(self::LOOKBACK_DAYS - 1);
        $daily = [];
        foreach (DB::table('analytics_reading_days')
            ->whereBetween('day', [$history->toDateString(), $today->toDateString()])
            ->where('seconds', '>', 0)->select('day', 'install_id', 'seconds')->cursor() as $row) {
            $daily[$row->day][$row->install_id] = (int) $row->seconds;
        }

        $points = [];
        for ($day = $first; $day <= $today; $day = $day->addDay()) {
            $date = $day->toDateString();
            $actual = $weighted = [];
            foreach ($daily[$date] ?? [] as $install => $seconds) {
                $visits = 1;
                for ($offset = 1; $offset < self::LOOKBACK_DAYS; $offset++) {
                    if (isset($daily[$day->subDays($offset)->toDateString()][$install])) {
                        $visits++;
                    }
                }
                $weight = $visits === 1 ? 1.0 : min(self::MAX_WEIGHT, 1 + $visits / 10);
                $actual[] = $seconds / 60;
                $weighted[] = $seconds / 60 * $weight;
            }
            $points[] = [
                'day' => $date,
                'actual' => self::median($actual),
                'weighted' => self::median($weighted),
                'readers' => count($actual),
                'mean' => $actual === [] ? null : array_sum($actual) / count($actual),
            ];
        }

        return $points;
    }

    private static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
