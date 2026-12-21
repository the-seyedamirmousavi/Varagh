<?php

namespace App\Services\Voices;

use App\Models\User;
use App\Models\VoiceListen;
use App\Models\VoiceWork;
use App\Support\ApiException;
use App\Support\Region;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How listeners find each other's recordings («کاوش»). Every published work gets a few honest signals:
 *
 *  - quality: the average of its stars, pulled towards a prior of 3.8 until enough reviews exist (Bayesian average,
 *    weight 5), and the share of listeners who finished it, pulled towards 40% (weight 10). A work with two 5-star
 *    reviews does not beat one with two hundred 4.8s; a work everyone abandons sinks.
 *  - engagement: log(1 + listeners + 3 × sales + 2 × comments), so a hundred listeners matter, a thousand more only
 *    a little more.
 *  - age: for "trending", engagement is divided by (hours since publishing + 2)^1.5, the way news sites keep the front
 *    page fresh.
 *
 * "For you" multiplies quality and engagement by what the listener likes: the categories they spend their listening
 * time in, creators they follow (×1.6), works in their language (×1.3; ×0.6 in another), and leaves out what they
 * finished. New works with few listeners get an exploration boost so new voices can be heard at all, and no list shows
 * more than two works of one creator. "Creators like you" are the creators of what people who listen to what you
 * listen to also listen to (co-listening), then the strongest voices of your favourite categories.
 */
class ExploreService
{
    private const PRIOR_STARS = 3.8;

    private const PRIOR_STARS_WEIGHT = 5;

    private const PRIOR_COMPLETION = 0.4;

    private const PRIOR_COMPLETION_WEIGHT = 10;

    public function __construct(private readonly VoiceService $voices)
    {
    }

    /** The explore page: a spotlight, "for you", trending, new voices, top rated, categories and creators to follow. */
    public function explore(?string $viewer): array
    {
        $works = $this->candidates();
        $creators = User::whereIn('id', $works->pluck('creator_id')->unique())->get()->keyBy('id');
        $taste = $this->taste($viewer);
        $now = Carbon::now();
        $present = fn (Collection $list) => $list->map(fn (VoiceWork $w) => $this->voices->summary($w, creator: $creators->get($w->creator_id)))->values()->all();

        $forYou = $this->diverse($works->reject(fn ($w) => $w->creator_id === $viewer || in_array($w->id, $taste['finished'], true))
            ->sortByDesc(fn ($w) => $this->personal($w, $taste, $now)), 12);
        $trending = $this->diverse($works->sortByDesc(fn ($w) => $this->trending($w, $now)), 12);
        $newVoices = $this->diverse($works->filter(fn ($w) => $w->published_at && $w->published_at->gt($now->copy()->subDays(14)))
            ->sortByDesc(fn ($w) => $this->quality($w) * (1 + 1 / (1 + $w->listeners))), 12);
        $topRated = $this->diverse($works->filter(fn ($w) => $w->rating_count >= 3)->sortByDesc(fn ($w) => $this->bayesStars($w)), 12);
        $spotlight = $works->filter(fn ($w) => $w->rating_count >= 3 && $this->bayesStars($w) >= 4.0)->sortByDesc(fn ($w) => $this->trending($w, $now))->first()
            ?? $trending->first();

        return Util::compact([
            'spotlight' => $spotlight === null ? null : $this->voices->summary($spotlight, creator: $creators->get($spotlight->creator_id)),
            'forYou' => $present($forYou),
            'trending' => $present($trending),
            'newVoices' => $present($newVoices),
            'topRated' => $present($topRated),
            'categories' => $this->categoriesWithCounts($works),
            'creators' => $this->creatorsToFollow($viewer, $taste, $works, $creators),
            'weeklyCreators' => app(CreatorActivityService::class)->weeklyTopCreators(10),
        ]);
    }

    /** One category, best first (quality × engagement × language). */
    public function category(string $slug, ?string $viewer): array
    {
        $taste = $this->taste($viewer);
        $now = Carbon::now();
        $works = $this->candidates()->where('category', $slug);
        $creators = User::whereIn('id', $works->pluck('creator_id')->unique())->get()->keyBy('id');

        return $works->sortByDesc(fn ($w) => $this->personal($w, $taste, $now))->take(60)->values()
            ->map(fn ($w) => $this->voices->summary($w, creator: $creators->get($w->creator_id)))->all();
    }

    /** Works and creators whose title, description or name contain [$q]. */
    public function search(string $q): array
    {
        $needle = mb_strtolower(trim($q));
        if (mb_strlen($needle) < 2) {
            throw ApiException::invalid('QUERY_TOO_SHORT', 'At least 2 characters');
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $needle).'%';
        $works = VoiceWork::where('status', 'PUBLISHED')
            ->where(fn ($w) => $w->whereRaw('lower(title) like ?', [$like])->orWhereRaw('lower(description) like ?', [$like]))
            ->orderByDesc('listeners')->limit(40)->get();
        $people = User::where('is_public', true)->where('enabled', true)
            ->where(fn ($w) => $w->whereRaw('lower(username) like ?', [$like])->orWhereRaw('lower(display_name) like ?', [$like]))
            ->whereIn('id', VoiceWork::where('status', 'PUBLISHED')->select('creator_id'))->limit(20)->get();

        return [
            'works' => $works->map(fn ($w) => $this->voices->summary($w))->all(),
            'creators' => $people->map(fn ($u) => $this->voices->creatorCard($u))->all(),
        ];
    }

    /** A creator's page: their card, numbers and published works. */
    public function creator(string $username, ?string $viewer): array
    {
        $user = User::whereRaw('lower(username) = ?', [mb_strtolower(ltrim($username, '@'))])->where('enabled', true)->first();
        if ($user === null || (! $user->is_public && $user->id !== $viewer)) {
            throw ApiException::notFound('CREATOR_NOT_FOUND', 'Not found');
        }
        $works = VoiceService::pageOrder(VoiceWork::where('creator_id', $user->id)->where('status', 'PUBLISHED'))->get();

        return $this->voices->creatorCard($user) + Util::compact([
            'bio' => $user->bio !== '' ? $user->bio : null,
            'followers' => DB::table('follows')->where('followee_id', $user->id)->count(),
            'following' => DB::table('follows')->where('follower_id', $user->id)->count(),
            'followedByMe' => $viewer === null ? null : DB::table('follows')->where('follower_id', $viewer)->where('followee_id', $user->id)->exists(),
            'isMe' => $viewer === $user->id,
            'workCount' => $works->count(),
            'listeners' => (int) $works->sum('listeners'),
            'rating' => ($n = (int) $works->sum('rating_count')) > 0 ? round($works->sum('rating_sum') / $n, 2) : null,
            'works' => $works->map(fn ($w) => $this->voices->summary($w, creator: $user))->all(),
            'business' => app(\App\Services\Business\BusinessService::class)->publicCard($user->id, \App\Support\Region::current()['language'] === 'en'),
        ]);
    }

    // ---------------------------------------------------------------- signals

    /** @return Collection<int, VoiceWork> */
    private function candidates(): Collection
    {
        return VoiceWork::where('status', 'PUBLISHED')->where('chapter_count', '>', 0)
            ->orderByDesc('published_at')->limit(2000)->get();
    }

    public function bayesStars(VoiceWork $w): float
    {
        return (self::PRIOR_STARS * self::PRIOR_STARS_WEIGHT + $w->rating_sum) / (self::PRIOR_STARS_WEIGHT + $w->rating_count);
    }

    public function bayesCompletion(VoiceWork $w): float
    {
        return (self::PRIOR_COMPLETION * self::PRIOR_COMPLETION_WEIGHT + $w->completions) / (self::PRIOR_COMPLETION_WEIGHT + $w->listeners);
    }

    /** 0..1: stars and finishing, together. */
    public function quality(VoiceWork $w): float
    {
        return 0.65 * ($this->bayesStars($w) / 5) + 0.35 * $this->bayesCompletion($w);
    }

    public function engagement(VoiceWork $w): float
    {
        return log(1 + $w->listeners + 3 * $w->completions + 2 * $w->comment_count);
    }

    public function trending(VoiceWork $w, Carbon $now): float
    {
        $hours = $w->published_at === null ? 1000 : max(0, $w->published_at->diffInMinutes($now) / 60);

        return (0.5 + $this->engagement($w)) * $this->quality($w) / pow($hours + 2, 1.5);
    }

    /** What this listener likes: time per category (shares), followed creators, language, what they finished. */
    private function taste(?string $viewer): array
    {
        $language = Region::current()['language'];
        if ($viewer === null) {
            return ['categories' => [], 'followed' => [], 'finished' => [], 'language' => $language];
        }
        $listens = VoiceListen::where('voice_listens.user_id', $viewer)
            ->join('voice_works', 'voice_works.id', '=', 'voice_listens.work_id')
            ->get(['voice_listens.work_id', 'voice_listens.listened_ms', 'voice_listens.completed', 'voice_works.category']);
        $total = max(1, (int) $listens->sum('listened_ms'));

        return [
            'categories' => $listens->groupBy('category')->map(fn ($rows) => $rows->sum('listened_ms') / $total)->all(),
            'followed' => DB::table('follows')->where('follower_id', $viewer)->pluck('followee_id')->all(),
            'finished' => $listens->where('completed', true)->pluck('work_id')->all(),
            'language' => $language,
        ];
    }

    public function personal(VoiceWork $w, array $taste, Carbon $now): float
    {
        $score = $this->quality($w) * (0.5 + $this->engagement($w));
        $score *= 1 + 1.5 * ($taste['categories'][$w->category] ?? 0); // up to 2.5x for the listener's favourite category
        if (in_array($w->creator_id, $taste['followed'], true)) {
            $score *= 1.6;
        }
        $score *= $w->language === $taste['language'] ? 1.3 : 0.6;
        // new voices get heard: young works with few listeners are lifted while they collect their first opinions
        $young = $w->published_at !== null && $w->published_at->gt($now->copy()->subDays(3));
        if ($young && $w->listeners < 20) {
            $score *= 1.4;
        }

        return $score;
    }

    /** At most two works of one creator, then the next best. */
    private function diverse(Collection $sorted, int $limit): Collection
    {
        $perCreator = [];

        return $sorted->filter(function (VoiceWork $w) use (&$perCreator) {
            $perCreator[$w->creator_id] = ($perCreator[$w->creator_id] ?? 0) + 1;

            return $perCreator[$w->creator_id] <= 2;
        })->take($limit)->values();
    }

    private function categoriesWithCounts(Collection $works): array
    {
        $counts = $works->countBy('category');

        return array_map(fn ($c) => $c + ['count' => (int) ($counts[$c['slug']] ?? 0)], $this->voices->categories());
    }

    /**
     * Creators to follow: those whose works are listened to by people who listen to what this listener listens to
     * (co-listening), then the best creators of the listener's favourite categories, then the most listened; never
     * the listener or someone they already follow.
     */
    private function creatorsToFollow(?string $viewer, array $taste, Collection $works, Collection $creators): array
    {
        $score = [];
        if ($viewer !== null) {
            $mine = VoiceListen::where('user_id', $viewer)->pluck('work_id');
            $neighbours = $mine->isEmpty() ? collect() : VoiceListen::whereIn('work_id', $mine)->where('user_id', '!=', $viewer)->distinct()->limit(500)->pluck('user_id');
            if ($neighbours->isNotEmpty()) {
                $theirs = VoiceListen::whereIn('voice_listens.user_id', $neighbours)->whereNotIn('voice_listens.work_id', $mine)
                    ->join('voice_works', 'voice_works.id', '=', 'voice_listens.work_id')->where('voice_works.status', 'PUBLISHED')
                    ->get(['voice_works.creator_id']);
                foreach ($theirs->countBy('creator_id') as $creatorId => $n) {
                    $score[$creatorId] = ($score[$creatorId] ?? 0) + 3 * $n;
                }
            }
        }
        foreach ($works as $w) {
            $affinity = $taste['categories'][$w->category] ?? 0;
            $score[$w->creator_id] = ($score[$w->creator_id] ?? 0) + $this->quality($w) * (0.2 + $affinity) * log(2 + $w->listeners);
        }
        unset($score[$viewer ?? '']);
        foreach ($taste['followed'] as $id) {
            unset($score[$id]);
        }
        arsort($score);
        $ids = array_slice(array_keys($score), 0, 10);
        $users = User::whereIn('id', $ids)->where('is_public', true)->where('enabled', true)->get()->keyBy('id');
        $counts = $works->countBy('creator_id');

        return array_values(array_filter(array_map(fn ($id) => ($u = $users->get($id))
            ? $this->voices->creatorCard($u) + ['workCount' => (int) ($counts[$id] ?? 0)]
            : null, $ids)));
    }
}
