<?php

namespace App\Services\Voices;

use App\Models\User;
use App\Models\VoiceWork;
use App\Services\Notifications\PushService;
use App\Support\ApiException;
use App\Support\Fa;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What keeps creators recording: every listener's like, review, comment and reply, and every milestone (the 10th,
 * 100th, 1000th listener or like) reaches the creator — in the app's activity list, and as a short notification on
 * their phone. Notifications are gathered: at most one every [DIGEST_HOURS] hours per creator, saying everything that
 * happened since ("۵ نفر «...» را پسندیدند و ۲ نظر تازه"), so attention feels good instead of noisy.
 */
final class CreatorActivityService
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public const DIGEST_HOURS = 3;

    /** Listener and like counts worth celebrating. */
    public const MILESTONES = [1, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];

    public function __construct(
        private readonly VoiceService $voices,
        private readonly PushService $push,
    ) {
    }

    // ---------------------------------------------------------------- likes

    /** @return array{liked: bool, likeCount: int} */
    public function like(string $userId, string $workId): array
    {
        $work = $this->voices->visible($workId, $userId);
        if ($work->status !== 'PUBLISHED') {
            throw ApiException::notFound('VOICE_NOT_FOUND', 'Not found');
        }
        if ($work->creator_id === $userId) {
            throw ApiException::forbidden('OWN_WORK', 'Creators do not like their own work');
        }
        $added = DB::transaction(function () use ($work, $userId) {
            $n = DB::table('voice_likes')->insertOrIgnore(['work_id' => $work->id, 'user_id' => $userId, 'created_at' => Carbon::now('UTC')->format(self::FORMAT)]);
            if ($n > 0) {
                VoiceWork::whereKey($work->id)->update(['like_count' => DB::raw('like_count + 1')]);
            }

            return $n > 0;
        });
        $count = (int) VoiceWork::whereKey($work->id)->value('like_count');
        if ($added) {
            $this->notify($work->creator_id, 'LIKE', $work->id, $userId, null);
            $this->milestone($work, 'likes', $count);
        }

        return ['liked' => true, 'likeCount' => $count];
    }

    /** @return array{liked: bool, likeCount: int} */
    public function unlike(string $userId, string $workId): array
    {
        $work = $this->voices->visible($workId, $userId);
        $removed = DB::transaction(function () use ($work, $userId) {
            $n = DB::table('voice_likes')->where('work_id', $work->id)->where('user_id', $userId)->delete();
            if ($n > 0) {
                VoiceWork::whereKey($work->id)->update(['like_count' => DB::raw('case when like_count > 0 then like_count - 1 else 0 end')]);
            }

            return $n > 0;
        });
        if ($removed) {
            // a like taken back before the creator saw it is not news
            DB::table('creator_notifications')->where('user_id', $work->creator_id)->where('kind', 'LIKE')->where('work_id', $work->id)
                ->where('actor_id', $userId)->whereNull('read_at')->whereNull('pushed_at')->delete();
        }

        return ['liked' => false, 'likeCount' => (int) VoiceWork::whereKey($work->id)->value('like_count')];
    }

    public function likedBy(?string $viewer, string $workId): bool
    {
        return $viewer !== null && DB::table('voice_likes')->where('work_id', $workId)->where('user_id', $viewer)->exists();
    }

    // ---------------------------------------------------------------- what happened to a creator's work

    /** Something happened that [$recipient] should hear about. Nothing for one's own actions; one like per listener a day. */
    public function notify(string $recipient, string $kind, ?string $workId, ?string $actorId, ?string $detail): void
    {
        if ($actorId !== null && $actorId === $recipient) {
            return;
        }
        $now = Carbon::now('UTC');
        if ($kind === 'LIKE' && DB::table('creator_notifications')->where('user_id', $recipient)->where('kind', 'LIKE')->where('work_id', $workId)
            ->where('actor_id', $actorId)->where('created_at', '>=', $now->copy()->subDay()->format(self::FORMAT))->exists()) {
            return;
        }
        DB::table('creator_notifications')->insert([
            'user_id' => $recipient, 'work_id' => $workId, 'kind' => $kind, 'actor_id' => $actorId,
            'detail' => $detail === null ? null : mb_substr(trim($detail), 0, 200), 'created_at' => $now->format(self::FORMAT),
        ]);
    }

    /** A counter of [$work] reached [$value]: celebrate the round ones. [$what] is listeners or likes. */
    public function milestone(VoiceWork $work, string $what, int $value): void
    {
        if (in_array($value, self::MILESTONES, true) && $value > 1) {
            $this->notify($work->creator_id, 'MILESTONE', $work->id, null, "{$what}:{$value}");
        }
    }

    /**
     * The creator's activity list, newest first, with who did it and on which work.
     *
     * @return array{unread: int, items: list<array>}
     */
    public function activity(string $userId, int $limit = 50): array
    {
        $rows = DB::table('creator_notifications')->where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('id')->limit(min(max($limit, 1), 200))->get();
        $actors = User::whereIn('id', $rows->pluck('actor_id')->filter()->unique()->all())->get()->keyBy('id');
        $works = VoiceWork::whereIn('id', $rows->pluck('work_id')->filter()->unique()->all())->get(['id', 'title'])->keyBy('id');

        return [
            'unread' => DB::table('creator_notifications')->where('user_id', $userId)->whereNull('read_at')->count(),
            'items' => $rows->map(fn ($r) => Util::compact([
                'id' => (int) $r->id, 'kind' => $r->kind, 'detail' => $r->detail,
                'work' => $r->work_id && $works->has($r->work_id) ? ['id' => $r->work_id, 'title' => $works[$r->work_id]->title] : null,
                'actor' => $r->actor_id && $actors->has($r->actor_id) ? $this->voices->creatorCard($actors[$r->actor_id]) : null,
                'createdAt' => Carbon::parse((string) $r->created_at, 'UTC')->getTimestampMs(), 'unread' => $r->read_at === null,
            ]))->values()->all(),
        ];
    }

    public function markRead(string $userId, ?int $id = null): void
    {
        DB::table('creator_notifications')->where('user_id', $userId)->when($id !== null, fn ($q) => $q->where('id', $id))->whereNull('read_at')->update(['read_at' => Carbon::now('UTC')->format(self::FORMAT)]);
    }

    /**
     * How the creator's published works are doing: totals, and this week against last week (new listeners, likes,
     * comments), plus the work that did best this week.
     */
    public function stats(string $userId): array
    {
        $works = VoiceWork::where('creator_id', $userId)->where('status', 'PUBLISHED')->get();
        $ids = $works->pluck('id')->all();
        $now = Carbon::now('UTC');
        $week = fn (int $back) => [$now->copy()->subDays(7 * ($back + 1))->format(self::FORMAT), $now->copy()->subDays(7 * $back)->format(self::FORMAT)];
        $count = function (string $table, array $range, bool $notMine = false) use ($ids, $userId) {
            if ($ids === []) {
                return 0;
            }

            return DB::table($table)->whereIn('work_id', $ids)->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
                ->when($notMine, fn ($q) => $q->where('user_id', '!=', $userId))->count();
        };
        $period = fn (int $back) => [
            'listeners' => $count('voice_listens', $week($back)), 'likes' => $count('voice_likes', $week($back)),
            'comments' => $count('voice_comments', $week($back), true),
        ];
        $thisWeek = $period(0);
        $lastWeek = $period(1);
        $best = null;
        if ($ids !== []) {
            [$from, $to] = $week(0);
            $scores = [];
            foreach (['voice_listens' => 1, 'voice_likes' => 2, 'voice_comments' => 3] as $table => $weight) {
                foreach (DB::table($table)->whereIn('work_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<', $to)
                    ->groupBy('work_id')->selectRaw('work_id, count(*) as n')->pluck('n', 'work_id') as $w => $n) {
                    $scores[$w] = ($scores[$w] ?? 0) + $weight * (int) $n;
                }
            }
            arsort($scores);
            $bestId = array_key_first($scores);
            $best = $bestId === null ? null : $this->voices->summary($works->firstWhere('id', $bestId));
        }

        return [
            'works' => $works->count(),
            'listeners' => (int) $works->sum('listeners'), 'likes' => (int) $works->sum('like_count'), 'comments' => (int) $works->sum('comment_count'),
            'listenedMinutes' => intdiv((int) $works->sum('listened_ms'), 60_000),
            'rating' => ($rc = (int) $works->sum('rating_count')) > 0 ? round((int) $works->sum('rating_sum') / $rc, 2) : null,
            'thisWeek' => $thisWeek, 'lastWeek' => $lastWeek, 'bestThisWeek' => $best,
        ];
    }

    /**
     * «صداهای پرانرژی این هفته»: creators whose works drew the most listeners, likes and comments in the last 7 days
     * (a comment counts three, a like two, a listener one), so new creators can rise without years of history.
     */
    public function weeklyTopCreators(int $limit = 10): array
    {
        $from = Carbon::now('UTC')->subDays(7)->format(self::FORMAT);
        $scores = [];
        $counts = [];
        foreach (['voice_listens' => ['listeners', 1], 'voice_likes' => ['likes', 2], 'voice_comments' => ['comments', 3]] as $table => [$key, $weight]) {
            $rows = DB::table($table.' as x')->join('voice_works as w', 'w.id', '=', 'x.work_id')->where('w.status', 'PUBLISHED')
                ->where('x.created_at', '>=', $from)->whereColumn('x.user_id', '!=', 'w.creator_id')
                ->groupBy('w.creator_id')->selectRaw('w.creator_id as c, count(*) as n')->pluck('n', 'c');
            foreach ($rows as $c => $n) {
                $scores[$c] = ($scores[$c] ?? 0) + $weight * (int) $n;
                $counts[$c][$key] = (int) $n;
            }
        }
        arsort($scores);
        $top = array_slice(array_keys($scores), 0, $limit);
        $users = User::whereIn('id', $top)->where('enabled', true)->get()->keyBy('id');

        return array_values(array_filter(array_map(fn ($c) => $users->has($c) ? $this->voices->creatorCard($users[$c]) + [
            'weekListeners' => $counts[$c]['listeners'] ?? 0, 'weekLikes' => $counts[$c]['likes'] ?? 0, 'weekComments' => $counts[$c]['comments'] ?? 0,
        ] : null, $top)));
    }

    // ---------------------------------------------------------------- the notification on the phone

    /**
     * Sends each creator one notification about what happened since the last one (not more often than every
     * [DIGEST_HOURS] hours). Runs from the scheduler.
     *
     * @return int how many creators were notified
     */
    public function pushDigests(): int
    {
        $now = Carbon::now('UTC');
        $sent = 0;
        foreach (DB::table('creator_notifications')->whereNull('pushed_at')->whereNull('read_at')->distinct()->pluck('user_id') as $userId) {
            $last = DB::table('creator_notifications')->where('user_id', $userId)->max('pushed_at');
            if ($last !== null && Carbon::parse((string) $last, 'UTC')->addHours(self::DIGEST_HOURS)->greaterThan($now)) {
                continue;
            }
            $rows = DB::table('creator_notifications')->where('user_id', $userId)->whereNull('pushed_at')->whereNull('read_at')->orderBy('id')->get();
            if ($rows->isEmpty()) {
                continue;
            }
            [$title, $body, $workId] = $this->digestText($rows);
            $this->push->sendToUser($userId, $title, $body, $workId);
            DB::table('creator_notifications')->whereIn('id', $rows->pluck('id')->all())->update(['pushed_at' => $now->format(self::FORMAT)]);
            $sent++;
        }

        return $sent;
    }

    /** @return array{0: string, 1: string, 2: ?string} title, body and the work it is mostly about */
    public function digestText($rows): array
    {
        $titles = VoiceWork::whereIn('id', $rows->pluck('work_id')->filter()->unique()->all())->pluck('title', 'id');
        $mainWork = $rows->whereNotNull('work_id')->countBy('work_id')->sortDesc()->keys()->first();
        $name = $mainWork !== null && $titles->has($mainWork) ? '«'.$titles[$mainWork].'»' : 'صدای شما';
        $milestone = $rows->firstWhere('kind', 'MILESTONE');
        if ($milestone !== null) {
            [$what, $n] = explode(':', (string) $milestone->detail) + [null, 0];
            $work = $titles[$milestone->work_id] ?? null;
            $title = '🎉 '.($work !== null ? '«'.$work.'»' : 'صدای شما').' به '.Fa::num((int) $n).' '.($what === 'likes' ? 'پسند' : 'شنونده').' رسید!';
        } elseif ($rows->every(fn ($r) => $r->kind === 'REPLY')) {
            $title = '💬 پاسخ تازه به نظر شما دربارهٔ '.$name;
        } else {
            $title = '🎙 '.$name.' شنیده می‌شود';
        }
        $parts = [];
        $likes = $rows->where('kind', 'LIKE')->count();
        $reviews = $rows->where('kind', 'REVIEW')->count();
        $comments = $rows->where('kind', 'COMMENT')->count();
        $replies = $rows->where('kind', 'REPLY')->count();
        if ($likes) {
            $parts[] = Fa::num($likes).' نفر پسندیدند';
        }
        if ($reviews) {
            $parts[] = Fa::num($reviews).' نقد و امتیاز تازه';
        }
        if ($comments) {
            $parts[] = Fa::num($comments).' نظر تازه';
        }
        if ($replies) {
            $parts[] = Fa::num($replies).' پاسخ به نظر شما';
        }
        $quote = $rows->whereIn('kind', ['REVIEW', 'COMMENT', 'REPLY'])->last()?->detail;
        $onlyReplies = $rows->every(fn ($r) => $r->kind === 'REPLY');
        $body = ($parts === [] ? 'شنونده‌ها منتظر صدای بعدی شما هستند.' : implode('، ', $parts).'.')
            .($quote ? ' «'.mb_substr($quote, 0, 80).'»' : '').($onlyReplies ? '' : ' بیایید ببینید و صدای بعدی را ضبط کنید.');

        return [$title, $body, $mainWork];
    }
}
