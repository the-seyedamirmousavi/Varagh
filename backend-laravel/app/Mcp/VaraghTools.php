<?php

namespace App\Mcp;

use App\Models\Book;
use App\Models\Category;
use App\Services\Admin\AdminBookService;
use App\Services\Analytics\AnalyticsReading;
use App\Services\Analytics\AnalyticsService;
use App\Services\Diagnostics\ApiLog;
use App\Support\LocalTime;
use App\Support\ApiException;
use App\Support\CurrentUser;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The tools the MCP server offers: enough of the store to reason about (books, categories, usage, gold views) and
 * who may read each book: everyone (FREE) or gold members only (GOLD). Books are not sold, so there are no prices.
 */
class VaraghTools
{
    public function __construct(private readonly AnalyticsService $analytics, private readonly AdminBookService $books)
    {
    }

    /** @return list<array{name: string, description: string, inputSchema: array}> */
    public function definitions(): array
    {
        return [
            ['name' => 'create_ai_profile', 'description' => 'Create a visibly AI-labeled account using the actual creation date. Only do this on an explicit admin request.',
                'inputSchema' => ['type' => 'object', 'required' => ['username', 'name'], 'properties' => [
                    'username' => ['type' => 'string'], 'name' => ['type' => 'string'], 'bio' => ['type' => 'string']]]],
            ['name' => 'configure_ai_profile', 'description' => 'On explicit admin request, configure the name, biography, skill and optional base64 JPEG avatar of a labeled AI account.',
                'inputSchema' => ['type' => 'object', 'required' => ['profileId', 'name', 'bio', 'skill'], 'properties' => [
                    'profileId' => ['type' => 'string'], 'name' => ['type' => 'string'], 'bio' => ['type' => 'string'],
                    'skill' => ['type' => 'string', 'enum' => ['book_context']], 'avatar' => ['type' => 'string']]]],
            ['name' => 'ai_profile_action', 'description' => 'On explicit admin request, act as a labeled AI profile. Use book_note for factual, spoiler-free book context without a rating. Use real identifiers from Varagh.',
                'inputSchema' => ['type' => 'object', 'required' => ['profileId', 'action', 'targetId'], 'properties' => [
                    'profileId' => ['type' => 'string'], 'targetId' => ['type' => 'string'],
                    'action' => ['type' => 'string', 'enum' => ['follow', 'book_review', 'book_note', 'voice_comment', 'voice_replies']],
                    'body' => ['type' => 'string'], 'stars' => ['type' => 'integer'], 'parentId' => ['type' => 'string']]]],
            ['name' => 'store_overview', 'description' => 'Start here: current Tehran time, how many books are free for everyone and how many for gold members only, categories, installs.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'list_categories', 'description' => 'All categories (slug, Persian and English name, number of published books).',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'search_books', 'description' => 'Published books by title/author text and/or category, with who may read them; returns ids for set_book_access.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'category' => ['type' => 'string', 'description' => 'category slug'],
                    'access' => ['type' => 'string', 'enum' => ['any', 'free', 'gold']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]]]],
            ['name' => 'set_book_access', 'description' => 'Makes books free for everyone (FREE) or for gold members only (GOLD). Show the titles to the user and ask before calling.',
                'inputSchema' => ['type' => 'object', 'required' => ['bookIds', 'access'], 'properties' => [
                    'bookIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 500], 'access' => ['type' => 'string', 'enum' => ['FREE', 'GOLD']]]]],
            ['name' => 'gold_views', 'description' => 'The most read and listened gold content this month (or a given month, YYYY-MM): minutes gold members spent on each title.',
                'inputSchema' => ['type' => 'object', 'properties' => ['month' => ['type' => 'string', 'description' => 'e.g. 2026-10; default this month'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]]]],
            ['name' => 'usage_summary', 'description' => 'App usage for the last N days: installs, active devices, opens and reading minutes.',
                'inputSchema' => ['type' => 'object', 'properties' => ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365]]]],
            ['name' => 'request_log', 'description' => 'For finding out why something fails on the server: the newest API requests (errors only by default) with status, '
                .'error code and message, user, app version, and for uploads the files, PHP upload errors and limits; plus this host\'s PHP upload limits. '
                .'Never contains tokens, passwords or bodies.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'errorsOnly' => ['type' => 'boolean', 'description' => 'default true'],
                    'renewals' => ['type' => 'boolean', 'description' => 'include the routine 401 TOKEN_EXPIRED answers (the app renews its token and retries); default false'],
                    'path' => ['type' => 'string', 'description' => 'part of the path, e.g. chapters'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]]]],
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    public function call(string $name, array $a): array
    {
        $admin = CurrentUser::requireId();

        return match ($name) {
            'create_ai_profile' => ['id' => app(\App\Services\Identity\AiProfiles::class)->create($admin, $a)->id],
            'ai_profile_action' => app(\App\Services\Identity\AiProfiles::class)->act($admin, $a),
            'configure_ai_profile' => app(\App\Services\Identity\AiProfiles::class)->configure($admin, $a),
            'store_overview' => $this->overview(),
            'list_categories' => ['categories' => $this->categories()],
            'search_books' => ['books' => $this->searchBooks($a)],
            'set_book_access' => ['changed' => $this->books->setAccess($admin, array_map('strtolower', array_map('strval', (array) ($a['bookIds'] ?? []))), (string) ($a['access'] ?? ''))],
            'gold_views' => ['month' => $month = (string) ($a['month'] ?? Carbon::now(LocalTime::zone())->format('Y-m')),
                'titles' => self::goldViews($month, min(max((int) ($a['limit'] ?? 15), 1), 50))],
            'usage_summary' => $this->usage((int) ($a['days'] ?? 30)),
            'request_log' => $this->requestLog($a),
            default => throw ApiException::notFound('UNKNOWN_TOOL', "Unknown tool {$name}"),
        };
    }

    private function requestLog(array $a): array
    {
        $rows = ApiLog::recent((bool) ($a['errorsOnly'] ?? true), (string) ($a['path'] ?? ''), min(max((int) ($a['limit'] ?? 30), 1), 100), (bool) ($a['renewals'] ?? false));
        $tz = LocalTime::zone();

        return [
            'php' => ApiLog::phpLimits(),
            'logging' => (string) config('varagh.diagnostics.api_log', 'all'),
            'requests' => array_map(fn ($r) => array_filter([
                'at' => Carbon::parse($r->created_at)->setTimezone($tz)->format('Y-m-d H:i:s'),
                'request' => $r->method.' '.$r->path, 'status' => (int) $r->status, 'ms' => (int) $r->duration_ms,
                'error' => $r->error_code, 'message' => $r->error_message, 'user' => $r->user_id ? substr($r->user_id, 0, 8) : null,
                'app' => $r->client, 'detail' => $r->detail ? json_decode($r->detail, true) : null,
            ], fn ($v) => $v !== null), $rows),
        ];
    }

    private function overview(): array
    {
        $tz = LocalTime::zone();
        $published = Book::where('origin', 'CATALOG')->where('status', 'PUBLISHED');

        return [
            'now' => Carbon::now($tz)->format('Y-m-d H:i').' ('.$tz.')',
            'books' => ['published' => (clone $published)->count(), 'free' => (clone $published)->where('access', 'FREE')->count(), 'gold' => (clone $published)->where('access', 'GOLD')->count()],
            'categories' => $this->categories(),
            'installs' => ['total' => DB::table('analytics_installs')->count(),
                'last7Days' => DB::table('analytics_installs')->where('first_seen_at', '>=', Carbon::now('UTC')->subDays(7)->format('Y-m-d H:i:s.u'))->count()],
            'notes' => ['Books are not sold: each is free for everyone or for gold members only. Gold comes from inviting friends, the panel or a welcome gift.'],
        ];
    }

    private function categories(): array
    {
        $counts = DB::table('book_categories as bc')->join('books as b', 'b.id', '=', 'bc.book_id')->where('b.status', 'PUBLISHED')
            ->groupBy('bc.category_id')->selectRaw('bc.category_id, count(*) as n')->pluck('n', 'category_id');

        return Category::orderBy('sort_order')->orderBy('slug')->get()
            ->map(fn (Category $c) => ['slug' => $c->slug, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en, 'books' => (int) ($counts[$c->id] ?? 0)])->all();
    }

    private function searchBooks(array $a): array
    {
        $q = Book::with('categories')->where('origin', 'CATALOG')->where('status', 'PUBLISHED');
        if (($text = trim((string) ($a['query'] ?? ''))) !== '') {
            $q->where(fn ($w) => $w->where('title', 'like', '%'.$text.'%')->orWhere('author', 'like', '%'.$text.'%'));
        }
        if (($cat = trim((string) ($a['category'] ?? ''))) !== '') {
            $q->whereHas('categories', fn ($c) => $c->where('slug', $cat));
        }
        match ($a['access'] ?? 'any') {
            'free' => $q->where('access', 'FREE'),
            'gold' => $q->where('access', 'GOLD'),
            default => null,
        };

        return $q->orderBy('title')->limit(min(max((int) ($a['limit'] ?? 20), 1), 50))->get()->map(fn (Book $b) => [
            'id' => $b->id, 'title' => $b->title, 'author' => $b->author, 'access' => $b->access, 'categories' => $b->categories->pluck('slug')->all(),
        ])->all();
    }

    /** Gold content by the minutes gold members spent on it in [$month] (books, audiobooks, readers' recordings). */
    public static function goldViews(string $month, int $limit): array
    {
        $rows = DB::table('listening_minutes')->where('month', $month)->where('paid', true)
            ->select('target_type', 'target_id', DB::raw('sum(ms) as ms'), DB::raw('count(distinct reader) as readers'))
            ->groupBy('target_type', 'target_id')->orderByDesc('ms')->limit($limit)->get();
        $books = DB::table('books')->whereIn('id', $rows->where('target_type', 'BOOK')->pluck('target_id'))->pluck('title', 'id');
        $voices = DB::table('voice_works')->whereIn('id', $rows->where('target_type', 'VOICE')->pluck('target_id'))->pluck('title', 'id');

        return $rows->map(fn ($r) => [
            'type' => $r->target_type === 'BOOK' ? 'book' : 'recording', 'id' => $r->target_id,
            'title' => ($r->target_type === 'BOOK' ? $books : $voices)->get($r->target_id) ?? '—',
            'goldMinutes' => intdiv((int) $r->ms, 60_000), 'goldReaders' => (int) $r->readers,
        ])->all();
    }

    private function usage(int $days): array
    {
        $s = $this->analytics->summary($days);
        $r = AnalyticsReading::report(min(max($days, 1), 365));

        return [
            'days' => $s['days'], 'installsTotal' => $s['installsTotal'], 'installsNew' => $s['installsNew'],
            'active1d' => $s['active1d'], 'active7d' => $s['active7d'], 'active30d' => $s['active30d'], 'opensTotal' => $s['opensTotal'],
            'readingMinutes' => (int) round($r['totalSeconds'] / 60), 'readingDevices' => $r['activeReaders'],
            'topScreens' => array_slice($s['topScreens'], 0, 8), 'topSearches' => array_slice($s['topSearches'], 0, 8),
        ];
    }
}
