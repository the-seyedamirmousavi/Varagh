<?php

namespace App\Services\Security;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Counts requests per client address in the cache and bans an address that keeps going over the limit
 * (config varagh.security.shield). Counting never touches the database; only a ban is written there, for the panel.
 */
class ShieldService
{
    public function enabled(): bool
    {
        return (bool) config('varagh.security.shield.enabled');
    }

    /** Null when [$ip] may go on; otherwise the seconds it must wait. */
    public function admit(string $ip): ?int
    {
        if ($this->allowed($ip)) {
            return null;
        }
        $c = config('varagh.security.shield');
        try {
            $bannedUntil = (int) Cache::get($this->key('ban', $ip), 0);
            $now = time();
            if ($bannedUntil > $now) {
                return $bannedUntil - $now;
            }
            // a short window against bursts and a minute against a steady stream
            $burst = $this->hit($this->key('b', $ip, intdiv($now, 10)), 10);
            $minute = $this->hit($this->key('m', $ip, intdiv($now, 60)), 60);
            if ($burst <= (int) $c['per_10_seconds'] && $minute <= (int) $c['per_minute']) {
                return null;
            }
            // over the limit: a strike, and after enough strikes a ban
            $strikes = $this->hit($this->key('s', $ip), (int) $c['strike_window_seconds']);
            if ($strikes >= (int) $c['strikes_before_ban']) {
                $this->ban($ip, (int) $c['ban_minutes'], $minute, 'AUTO');

                return (int) $c['ban_minutes'] * 60;
            }

            return $burst > (int) $c['per_10_seconds'] ? 10 - $now % 10 : 60 - $now % 60;
        } catch (Throwable $e) {
            report($e); // a broken cache must not take the site down with it

            return null;
        }
    }

    public function ban(string $ip, int $minutes, int $hits, string $reason, ?string $adminId = null): void
    {
        $until = Carbon::now()->addMinutes($minutes);
        Cache::put($this->key('ban', $ip), $until->getTimestamp(), $until);
        try {
            $now = Carbon::now()->format('Y-m-d H:i:s.u');
            DB::table('shield_bans')->updateOrInsert(['ip' => $ip], [
                'until' => $until->format('Y-m-d H:i:s.u'), 'hits' => $hits, 'reason' => $reason, 'banned_by' => $adminId, 'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function unban(string $ip): void
    {
        Cache::forget($this->key('ban', $ip));
        Cache::forget($this->key('s', $ip));
        DB::table('shield_bans')->where('ip', $ip)->delete();
    }

    /** Bans still running, newest first. */
    public function bans(): array
    {
        return DB::table('shield_bans')->where('until', '>', Carbon::now()->format('Y-m-d H:i:s.u'))->orderByDesc('created_at')->limit(200)->get()
            ->map(fn ($b) => ['ip' => $b->ip, 'until' => $b->until, 'hits' => (int) $b->hits, 'reason' => $b->reason])->all();
    }

    /** Addresses never counted: the configured allow list (the office, a monitor) and the machine itself. */
    public function allowed(string $ip): bool
    {
        $list = array_merge(['127.0.0.1', '::1'], (array) config('varagh.security.shield.allow'));

        return IpUtils::checkIp($ip, $list);
    }

    private function hit(string $key, int $seconds): int
    {
        Cache::add($key, 0, $seconds);

        return (int) Cache::increment($key);
    }

    private function key(string ...$parts): string
    {
        return 'shield:'.implode(':', $parts);
    }
}
