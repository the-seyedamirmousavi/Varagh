<?php

namespace App\Services\Activity;

use App\Models\User;
use App\Services\Analytics\AnalyticsReading;
use App\Support\PublicUrls;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «پرمطالعه‌ترین‌ها»: readers ranked by how long they read in the app this week, this month or ever. The minutes are
 * the app's own reading sessions (any book, from the store or the reader's own files), counted per phone and given to
 * the account signed in on it. Only readers with an account appear (every profile is public); nobody is listed with a
 * phone number or e-mail, only the name and username they chose.
 */
final class LeaderboardService
{
    public const PERIODS = ['week' => 7, 'month' => 30, 'all' => null];

    private const LIMIT = 50;

    /**
     * @return array{period: string, items: list<array>, me: ?array}
     */
    public function top(string $period, ?string $viewerId, ?string $installId): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'week';
        $rows = $this->ranking($period);
        $top = array_slice($rows, 0, self::LIMIT);
        $users = User::whereIn('id', array_column($top, 'user_id'))->where('enabled', true)->where('is_public', true)
            ->get(['id', 'username', 'display_name', 'avatar_key', 'is_ai'])->keyBy('id');
        $items = [];
        foreach ($top as $i => $r) {
            $user = $users->get($r['user_id']);
            if ($user !== null) {
                $items[] = $this->present($user, $r['minutes'], $i + 1, $viewerId);
            }
        }

        $me = null;
        if ($viewerId !== null) {
            $pos = array_search($viewerId, array_column($rows, 'user_id'), true);
            $me = $pos === false
                ? ['rank' => null, 'minutes' => 0, 'signedIn' => true]
                : ['rank' => $pos + 1, 'minutes' => $rows[$pos]['minutes'], 'signedIn' => true];
        } elseif ($installId !== null) {
            // without an account the reader is not listed, but sees their own minutes (and that signing in would list them)
            $seconds = (int) $this->days($period)->where('install_id', strtolower($installId))->sum('seconds');
            $me = ['rank' => null, 'minutes' => intdiv($seconds, 60), 'signedIn' => false];
        }

        return ['period' => $period, 'items' => $items, 'me' => $me];
    }

    /** @return list<array{user_id: string, minutes: int}> best first; readers with less than a minute are left out */
    private function ranking(string $period): array
    {
        // the same for everyone: worked out at most once a minute, however many phones open the list
        return Cache::remember("leaderboard:{$period}", 60, fn () => $this->days($period)
            ->join('analytics_installs as i', 'i.install_id', '=', 'd.install_id')
            ->join('users as u', 'u.id', '=', 'i.user_id')
            ->where('u.enabled', true)->where('u.is_public', true)
            ->groupBy('u.id')->havingRaw('sum(d.seconds) >= 60')
            ->orderByRaw('sum(d.seconds) desc')->orderBy('u.id')
            ->selectRaw('u.id as user_id, sum(d.seconds) as seconds')
            ->get()->map(fn ($r) => ['user_id' => (string) $r->user_id, 'minutes' => intdiv((int) $r->seconds, 60)])->all());
    }

    private function days(string $period)
    {
        $q = DB::table('analytics_reading_days as d');
        if (($days = self::PERIODS[$period]) !== null) {
            // days are counted in the analytics calendar (Tehran), like the panel's reading report
            $q->where('d.day', '>=', Carbon::now(AnalyticsReading::timezone())->subDays($days - 1)->toDateString());
        }

        return $q;
    }

    private function present(User $u, int $minutes, int $rank, ?string $viewerId): array
    {
        return array_filter([
            'rank' => $rank,
            'userId' => $u->id,
            'username' => $u->username,
            'goldUntil' => app(\App\Services\Commerce\PremiumService::class)->publicGoldUntil($u->id),
            'displayName' => $u->publicDisplayName(),
            'avatarUrl' => $u->avatar_key === null ? null : PublicUrls::avatar($u->id),
            'minutes' => $minutes,
            'isMe' => $viewerId !== null && $viewerId === $u->id,
        ], fn ($v) => $v !== null);
    }
}
