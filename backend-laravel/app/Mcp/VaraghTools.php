<?php

namespace App\Mcp;

use App\Models\Book;
use App\Models\Category;
use App\Services\Analytics\AnalyticsReading;
use App\Services\Analytics\AnalyticsService;
use App\Services\Commerce\DiscountService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The tools the MCP server offers: enough of the store to reason about (books, categories, usage) and the full
 * life of a discount (preview, create, change, switch on/off, delete, see who used it).
 */
class VaraghTools
{
    public function __construct(private readonly DiscountService $discounts, private readonly AnalyticsService $analytics)
    {
    }

    /** @return list<array{name: string, description: string, inputSchema: array}> */
    public function definitions(): array
    {
        $id = ['type' => 'string', 'description' => 'Discount id (from list_discounts / create_discount).'];
        $spec = [
            'name' => ['type' => 'string', 'description' => 'Short name shown to readers, e.g. "تخفیف شب یلدا".'],
            'occasion' => ['type' => 'string', 'description' => 'The event it is for, e.g. "شب یلدا", "نوروز" (optional).'],
            'description' => ['type' => 'string', 'description' => 'Notes for the admin (optional).'],
            'percent' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Percent off. 100 = the books become free for the people it covers.'],
            'scope' => ['type' => 'string', 'enum' => ['all', 'categories', 'books'], 'description' => 'Which books: all paid books, some categories, or a list of books.'],
            'categories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Category slugs (see list_categories), with scope=categories.'],
            'bookIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Book ids (see search_books), with scope=books.'],
            'audience' => ['type' => 'string', 'enum' => ['everyone', 'first_installs'], 'description' => 'everyone, or only the first N installations of the app counted from startsAt.'],
            'firstInstalls' => ['type' => 'integer', 'minimum' => 1, 'description' => 'With audience=first_installs: how many installations (e.g. 100).'],
            'installWindowDays' => ['type' => 'integer', 'minimum' => 1, 'description' => 'With audience=first_installs: the discount lasts this many days after each one installed (e.g. 30 for "for a month").'],
            'maxRedemptions' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only the first N people who use it (e.g. "the first 100 people").'],
            'startsAt' => ['type' => 'string', 'description' => 'Start, Tehran time: "2026-12-21" or "2026-12-21 18:00" (default: now).'],
            'endsAt' => ['type' => 'string', 'description' => 'End, Tehran time (a bare date means the end of that day). Omit for no end.'],
            'active' => ['type' => 'boolean', 'description' => 'Default true.'],
        ];

        return [
            ['name' => 'store_overview', 'description' => 'Start here: current Tehran time, store size, categories with book counts, running discounts and install numbers.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'list_categories', 'description' => 'All categories (slug, Persian and English name, number of published books).',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'search_books', 'description' => 'Published books by title/author text and/or category; returns ids for scope=books.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string'], 'category' => ['type' => 'string', 'description' => 'Category slug'],
                    'priced' => ['type' => 'string', 'enum' => ['any', 'free', 'paid']], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]]]],
            ['name' => 'list_discounts', 'description' => 'Discounts with their status (RUNNING, SCHEDULED, ENDED, OFF), conditions in Persian and how many people used them.',
                'inputSchema' => ['type' => 'object', 'properties' => ['include_inactive' => ['type' => 'boolean', 'description' => 'Default true.']]]],
            ['name' => 'preview_discount', 'description' => 'Checks a discount and describes it (in Persian) with the books it reaches, WITHOUT saving. Use before create_discount and show the summary to the user.',
                'inputSchema' => ['type' => 'object', 'properties' => $spec, 'required' => ['name', 'percent']]],
            ['name' => 'create_discount', 'description' => 'Creates (and by default switches on) a discount. Same fields as preview_discount.',
                'inputSchema' => ['type' => 'object', 'properties' => $spec, 'required' => ['name', 'percent']]],
            ['name' => 'update_discount', 'description' => 'Changes some fields of a discount; fields you leave out stay as they are.',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id] + $spec, 'required' => ['id']]],
            ['name' => 'set_discount_active', 'description' => 'Switches a discount on or off.',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id, 'active' => ['type' => 'boolean']], 'required' => ['id', 'active']]],
            ['name' => 'delete_discount', 'description' => 'Deletes a discount and its usage records (prefer set_discount_active=false to keep the history).',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id], 'required' => ['id']]],
            ['name' => 'discount_uses', 'description' => 'Who used a discount on which book (newest first).',
                'inputSchema' => ['type' => 'object', 'properties' => ['id' => $id, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500]], 'required' => ['id']]],
            ['name' => 'usage_summary', 'description' => 'App usage for the last N days: installs, active devices, opens and reading minutes.',
                'inputSchema' => ['type' => 'object', 'properties' => ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365]]]],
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
            'store_overview' => $this->overview(),
            'list_categories' => ['categories' => $this->categories()],
            'search_books' => ['books' => $this->searchBooks($a)],
            'list_discounts' => ['discounts' => $this->discounts->list((bool) ($a['include_inactive'] ?? true))],
            'preview_discount' => $this->discounts->preview($a),
            'create_discount' => ['created' => $this->discounts->view($this->discounts->create($admin, $a, 'MCP'))],
            'update_discount' => ['updated' => $this->discounts->view($this->discounts->update($admin, (string) ($a['id'] ?? ''), array_diff_key($a, ['id' => 1])))],
            'set_discount_active' => ['discount' => $this->discounts->view($this->discounts->setActive($admin, (string) ($a['id'] ?? ''), (bool) ($a['active'] ?? false)))],
            'delete_discount' => $this->delete($admin, (string) ($a['id'] ?? '')),
            'discount_uses' => ['uses' => $this->discounts->uses((string) ($a['id'] ?? ''), min(max((int) ($a['limit'] ?? 100), 1), 500))],
            'usage_summary' => $this->usage((int) ($a['days'] ?? 30)),
            default => throw ApiException::notFound('UNKNOWN_TOOL', "Unknown tool {$name}"),
        };
    }

    private function delete(string $admin, string $id): array
    {
        $this->discounts->delete($admin, $id);

        return ['deleted' => $id];
    }

    private function overview(): array
    {
        $tz = DiscountService::timezone();
        $published = Book::where('origin', 'CATALOG')->where('status', 'PUBLISHED');

        return [
            'now' => Carbon::now($tz)->format('Y-m-d H:i').' ('.$tz.')',
            'books' => ['published' => (clone $published)->count(), 'paid' => (clone $published)->where('price_amount', '>', 0)->count(), 'free' => (clone $published)->where('price_amount', 0)->count()],
            'categories' => $this->categories(),
            'runningDiscounts' => array_values(array_map(fn ($d) => ['id' => $d['id'], 'name' => $d['name'], 'summary' => $d['summary'], 'people' => $d['people']],
                array_filter($this->discounts->list(false), fn ($d) => $d['status'] === 'RUNNING'))),
            'installs' => ['total' => DB::table('analytics_installs')->count(),
                'last7Days' => DB::table('analytics_installs')->where('first_seen_at', '>=', Carbon::now('UTC')->subDays(7)->format('Y-m-d H:i:s.u'))->count()],
            'notes' => [
                'This app version has no accounts: readers cannot pay, so only 100% discounts (free) are usable in the app right now; smaller discounts are shown as a lower price but buying says "coming soon".',
                '"the first N people" = maxRedemptions; "the first N installs" = audience first_installs + firstInstalls; "for a month after install" = installWindowDays 30.',
            ],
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
        match ($a['priced'] ?? 'any') {
            'free' => $q->where('price_amount', 0),
            'paid' => $q->where('price_amount', '>', 0),
            default => null,
        };

        return $q->orderBy('title')->limit(min(max((int) ($a['limit'] ?? 20), 1), 50))->get()->map(fn (Book $b) => [
            'id' => $b->id, 'title' => $b->title, 'author' => $b->author, 'price' => (int) $b->price_amount, 'currency' => $b->price_currency,
            'categories' => $b->categories->pluck('slug')->all(),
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
