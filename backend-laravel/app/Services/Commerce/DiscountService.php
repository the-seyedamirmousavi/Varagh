<?php

namespace App\Services\Commerce;

use App\Models\Book;
use App\Models\Category;
use App\Models\Discount;
use App\Services\AuditService;
use App\Support\ApiException;
use App\Support\CurrentInstall;
use App\Support\CurrentUser;
use App\Support\Util;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Discounts with conditions: which books (all, some categories, some books), for whom (everybody, or the first N
 * installations of the app counted from the start, each for a number of days after installing), how many people
 * (the first N who use it) and when (start, optional end). 100% makes a book free for those people.
 *
 * The price a reader sees, the price of an order and the "free download" check all ask {@see best()}; when
 * several discounts fit, the largest one wins. Without accounts, "a person" is an installation of the app
 * (X-Install-Id); a signed-in reader counts as their account. A premium member gets 100% off everything (an unsaved
 * "premium" discount, see {@see premiumDeal()}).
 */
class DiscountService
{
    /** The id the app sees on the "discount" of a premium member. */
    public const PREMIUM = 'premium';

    /** @var Collection<int, Discount>|null discounts running right now, loaded once per request */
    private ?Collection $running = null;

    private array $rankMemo = [];

    private array $peopleMemo = [];

    public function __construct(private readonly AuditService $audit, private readonly PremiumService $premium)
    {
    }

    public static function timezone(): string
    {
        return (string) config('varagh.analytics.timezone', 'Asia/Tehran');
    }

    // ---------------------------------------------------------------- pricing

    /**
     * The best discount on [$book] for this person right now, or null.
     *
     * @return array{discount: Discount, percent: int, final: int}|null
     */
    public function best(Book $book, ?string $installId, ?string $userId): ?array
    {
        $price = (int) $book->price_amount;
        if ($price <= 0) {
            return null;
        }
        if ($this->premium->isActive($installId, $userId)) {
            return $this->premiumDeal($installId, $userId);
        }
        $best = null;
        foreach ($this->running() as $d) {
            if (! $this->appliesTo($d, $book) || ! $this->eligible($d, $installId, $userId)) {
                continue;
            }
            if ($best === null || $d->percent > $best->percent) {
                $best = $d;
            }
        }
        if ($best === null) {
            return null;
        }
        $final = $best->percent >= 100 ? 0 : max(0, (int) round($price * (100 - $best->percent) / 100));

        return ['discount' => $best, 'percent' => (int) $best->percent, 'final' => $final];
    }

    /** Membership as a discount: every book free while it runs ("ends" when the membership does). */
    private function premiumDeal(?string $installId, ?string $userId): array
    {
        $d = new Discount(['name' => 'اشتراک طلایی', 'occasion' => null, 'percent' => 100, 'ends_at' => $this->premium->status($installId, $userId)['endsAt']]);
        $d->id = self::PREMIUM;

        return ['discount' => $d, 'percent' => 100, 'final' => 0];
    }

    /** The best discount for whoever sent this request. */
    public function forViewer(Book $book): ?array
    {
        return $this->best($book, CurrentInstall::id(), CurrentUser::id());
    }

    /** What [$book] costs this person (the catalog price when no discount applies). */
    public function priceFor(Book $book, ?string $installId, ?string $userId): int
    {
        return $this->best($book, $installId, $userId)['final'] ?? (int) $book->price_amount;
    }

    /** Remembers that this person used the discount on this book (once per person and book). */
    public function redeem(Discount $d, Book $book, ?string $installId, ?string $userId, ?string $orderId, int $before, int $after): void
    {
        $subject = self::subject($installId, $userId);
        if ($subject === null || ! $d->exists) { // premium membership is not a stored discount
            return;
        }
        DB::table('discount_redemptions')->insertOrIgnore([
            'discount_id' => $d->id, 'subject' => $subject, 'install_id' => $installId, 'user_id' => $userId, 'book_id' => $book->id,
            'order_id' => $orderId, 'amount_before' => $before, 'amount_after' => $after, 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        unset($this->peopleMemo[$d->id]);
    }

    private static function subject(?string $installId, ?string $userId): ?string
    {
        return $userId !== null ? 'user:'.$userId : ($installId !== null ? 'install:'.$installId : null);
    }

    /** @return Collection<int, Discount> */
    private function running(): Collection
    {
        if ($this->running === null) {
            $now = Carbon::now()->format('Y-m-d H:i:s.u'); // with microseconds, like the stored times
            $this->running = Discount::where('active', true)->where('starts_at', '<=', $now)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->get();
        }

        return $this->running;
    }

    private function appliesTo(Discount $d, Book $book): bool
    {
        return match ($d->scope) {
            'ALL' => true,
            'BOOKS' => in_array($book->id, (array) $d->book_ids, true),
            'CATEGORIES' => array_intersect($book->categories->pluck('slug')->all(), (array) $d->category_slugs) !== [],
            default => false,
        };
    }

    private function eligible(Discount $d, ?string $installId, ?string $userId): bool
    {
        if ($d->audience === 'FIRST_INSTALLS' && ! $this->isEarlyInstall($d, $installId)) {
            return false;
        }
        if ($d->max_redemptions !== null) {
            $subject = self::subject($installId, $userId);
            if ($subject === null) {
                return false; // cannot count an anonymous stranger among "the first N people"
            }
            [$people, $mine] = $this->people($d, $subject);
            if (! $mine && $people >= $d->max_redemptions) {
                return false;
            }
        }

        return true;
    }

    /** Is this installation among the first N made since the discount started, and still within its days? */
    private function isEarlyInstall(Discount $d, ?string $installId): bool
    {
        if ($installId === null) {
            return false;
        }
        $key = $d->id.'|'.$installId;
        if (! array_key_exists($key, $this->rankMemo)) {
            $row = DB::table('analytics_installs')->where('install_id', $installId)->first();
            $start = $d->starts_at->copy()->utc()->format('Y-m-d H:i:s.u');
            if ($row === null || $row->first_seen_at < $start) {
                $this->rankMemo[$key] = null;
            } else {
                $earlier = DB::table('analytics_installs')->where('first_seen_at', '>=', $start)
                    ->where(fn ($q) => $q->where('first_seen_at', '<', $row->first_seen_at)
                        ->orWhere(fn ($q) => $q->where('first_seen_at', $row->first_seen_at)->where('install_id', '<', $installId)))
                    ->count();
                $this->rankMemo[$key] = ['rank' => $earlier, 'firstSeen' => Carbon::parse($row->first_seen_at, 'UTC')];
            }
        }
        $info = $this->rankMemo[$key];
        if ($info === null || $info['rank'] >= (int) $d->first_installs) {
            return false;
        }

        return $d->install_window_days === null || Carbon::now()->lessThan($info['firstSeen']->copy()->addDays($d->install_window_days));
    }

    /** @return array{0: int, 1: bool} how many different people used it, and whether [$subject] is one of them */
    private function people(Discount $d, string $subject): array
    {
        $this->peopleMemo[$d->id] ??= DB::table('discount_redemptions')->where('discount_id', $d->id)->distinct()->pluck('subject')->flip()->all();

        return [count($this->peopleMemo[$d->id]), isset($this->peopleMemo[$d->id][$subject])];
    }

    // ---------------------------------------------------------------- managing discounts

    /**
     * Turns a description of a discount (from the panel form or from the MCP tools) into columns. Fields:
     * name, occasion?, description?, percent (1-100), scope (all|categories|books), categories[] (slugs),
     * bookIds[], audience (everyone|first_installs), firstInstalls, installWindowDays?, maxRedemptions?,
     * startsAt?, endsAt? (ISO 8601, or "YYYY-MM-DD[ HH:MM]" in Tehran time), active?.
     */
    public function normalize(array $in, ?Discount $existing = null): array
    {
        $get = fn (string $k, $default = null) => array_key_exists($k, $in) ? $in[$k] : $default;
        $old = $existing === null ? [] : $this->view($existing);

        $name = trim((string) $get('name', $old['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200) {
            throw ApiException::invalid('INVALID_NAME', 'یک نام برای تخفیف بنویسید (حداکثر ۲۰۰ نویسه).');
        }
        $percent = $get('percent', $old['percent'] ?? null);
        if (! is_numeric($percent) || (int) $percent < 1 || (int) $percent > 100) {
            throw ApiException::invalid('INVALID_PERCENT', 'درصد تخفیف باید بین ۱ تا ۱۰۰ باشد (۱۰۰ یعنی رایگان).');
        }

        $categories = array_values(array_unique(array_filter(array_map(fn ($s) => strtolower(trim((string) $s)), (array) $get('categories', $old['categories'] ?? [])))));
        $bookIds = array_values(array_unique(array_filter(array_map(fn ($s) => strtolower(trim((string) $s)), (array) $get('bookIds', $old['bookIds'] ?? [])))));
        $scope = strtoupper((string) $get('scope', $old['scope'] ?? ($bookIds !== [] ? 'BOOKS' : ($categories !== [] ? 'CATEGORIES' : 'ALL'))));
        if (! in_array($scope, ['ALL', 'CATEGORIES', 'BOOKS'], true)) {
            throw ApiException::invalid('INVALID_SCOPE', 'دامنه باید all، categories یا books باشد.');
        }
        if ($scope === 'CATEGORIES') {
            if ($categories === []) {
                throw ApiException::invalid('NO_CATEGORIES', 'دست‌کم یک دسته انتخاب کنید.');
            }
            $known = Category::whereIn('slug', $categories)->pluck('slug')->all();
            if ($missing = array_diff($categories, $known)) {
                throw ApiException::invalid('UNKNOWN_CATEGORY', 'این دسته‌ها وجود ندارند: '.implode('، ', $missing));
            }
        }
        if ($scope === 'BOOKS') {
            if ($bookIds === [] || array_filter($bookIds, fn ($id) => ! Str::isUuid($id))) {
                throw ApiException::invalid('NO_BOOKS', 'شناسهٔ کتاب‌ها را درست بدهید.');
            }
            $known = Book::whereIn('id', $bookIds)->where('origin', 'CATALOG')->pluck('id')->all();
            if ($missing = array_diff($bookIds, $known)) {
                throw ApiException::invalid('UNKNOWN_BOOK', 'این کتاب‌ها پیدا نشدند: '.implode(', ', $missing));
            }
        }

        $audience = strtoupper((string) $get('audience', $old['audience'] ?? 'EVERYONE'));
        if (! in_array($audience, ['EVERYONE', 'FIRST_INSTALLS'], true)) {
            throw ApiException::invalid('INVALID_AUDIENCE', 'مخاطب باید everyone یا first_installs باشد.');
        }
        $firstInstalls = $this->positiveOrNull($get('firstInstalls', $old['firstInstalls'] ?? null), 'firstInstalls');
        if ($audience === 'FIRST_INSTALLS' && $firstInstalls === null) {
            throw ApiException::invalid('NO_FIRST_INSTALLS', 'برای «نصب‌های اول»، تعداد را بدهید (مثلاً ۱۰۰).');
        }
        $window = $this->positiveOrNull($get('installWindowDays', $old['installWindowDays'] ?? null), 'installWindowDays');
        $max = $this->positiveOrNull($get('maxRedemptions', $old['maxRedemptions'] ?? null), 'maxRedemptions');

        $startsAt = $this->time($get('startsAt', isset($old['startsAt']) ? Carbon::createFromTimestampMs($old['startsAt'])->toIso8601String() : null), false) ?? Carbon::now();
        $endsRaw = array_key_exists('endsAt', $in) ? $in['endsAt'] : (isset($old['endsAt']) ? Carbon::createFromTimestampMs($old['endsAt'])->toIso8601String() : null);
        $endsAt = $this->time($endsRaw, true);
        if ($endsAt !== null && ! $endsAt->greaterThan($startsAt)) {
            throw ApiException::invalid('INVALID_DATES', 'پایان تخفیف باید بعد از شروعش باشد.');
        }

        return [
            'name' => $name,
            'occasion' => ($o = trim((string) $get('occasion', $old['occasion'] ?? ''))) === '' ? null : mb_substr($o, 0, 120),
            'description' => ($t = trim((string) $get('description', $old['description'] ?? ''))) === '' ? null : mb_substr($t, 0, 2000),
            'percent' => (int) $percent,
            'scope' => $scope,
            'category_slugs' => $scope === 'CATEGORIES' ? $categories : null,
            'book_ids' => $scope === 'BOOKS' ? $bookIds : null,
            'audience' => $audience,
            'first_installs' => $audience === 'FIRST_INSTALLS' ? $firstInstalls : null,
            'install_window_days' => $audience === 'FIRST_INSTALLS' ? $window : null,
            'max_redemptions' => $max,
            'starts_at' => $startsAt->copy()->utc(),
            'ends_at' => $endsAt?->copy()->utc(),
            'active' => filter_var($get('active', $old['active'] ?? true), FILTER_VALIDATE_BOOL),
        ];
    }

    private function positiveOrNull(mixed $v, string $field): ?int
    {
        if ($v === null || $v === '' || $v === false) {
            return null;
        }
        if (! is_numeric($v) || (int) $v < 1) {
            throw ApiException::invalid('INVALID_NUMBER', "{$field} باید عددی بزرگ‌تر از صفر باشد.");
        }

        return (int) $v;
    }

    /** "2026-12-21", "2026-12-21 18:00" (Tehran time) or a full ISO 8601 time. An end given as a bare date is the end of that day. */
    private function time(mixed $v, bool $isEnd): ?CarbonInterface
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            $s = trim((string) $v);
            $t = Carbon::parse($s, self::timezone());
            if ($isEnd && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
                $t = $t->endOfDay();
            }

            return $t;
        } catch (Throwable) {
            throw ApiException::invalid('INVALID_DATE', "تاریخ «{$v}» را نفهمیدم؛ به شکل 2026-12-21 یا 2026-12-21 18:00 بنویسید.");
        }
    }

    public function create(string $adminId, array $in, string $via = 'PANEL'): Discount
    {
        $now = Carbon::now();
        $d = Discount::create($this->normalize($in) + ['created_via' => $via, 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now]);
        $this->audit->admin($adminId, 'DISCOUNT_CREATED', 'Discount', $d->id, "via={$via} percent={$d->percent} scope={$d->scope} audience={$d->audience}");
        $this->running = null;

        return $d;
    }

    public function update(string $adminId, string $id, array $in): Discount
    {
        $d = $this->find($id);
        $d->fill($this->normalize($in, $d) + ['updated_at' => Carbon::now()])->save();
        $this->audit->admin($adminId, 'DISCOUNT_UPDATED', 'Discount', $d->id);
        $this->running = null;

        return $d;
    }

    public function setActive(string $adminId, string $id, bool $active): Discount
    {
        $d = $this->find($id);
        $d->fill(['active' => $active, 'updated_at' => Carbon::now()])->save();
        $this->audit->admin($adminId, $active ? 'DISCOUNT_ENABLED' : 'DISCOUNT_DISABLED', 'Discount', $d->id);
        $this->running = null;

        return $d;
    }

    public function delete(string $adminId, string $id): void
    {
        $d = $this->find($id);
        $d->delete(); // its redemption records go with it; orders keep their price
        $this->audit->admin($adminId, 'DISCOUNT_DELETED', 'Discount', $id, $d->name);
        $this->running = null;
    }

    public function find(string $id): Discount
    {
        return (Str::isUuid($id) ? Discount::find(strtolower($id)) : null) ?? throw ApiException::notFound('DISCOUNT_NOT_FOUND', 'تخفیفی با این شناسه نیست.');
    }

    /** @return list<array> newest first */
    public function list(bool $includeInactive = true): array
    {
        $q = Discount::orderByDesc('created_at');
        if (! $includeInactive) {
            $q->where('active', true);
        }

        return $q->get()->map(fn (Discount $d) => $this->view($d))->all();
    }

    public function view(Discount $d): array
    {
        $now = Carbon::now();
        $status = ! $d->active ? 'OFF' : ($d->starts_at->greaterThan($now) ? 'SCHEDULED' : ($d->ends_at !== null && ! $d->ends_at->greaterThan($now) ? 'ENDED' : 'RUNNING'));
        $people = DB::table('discount_redemptions')->where('discount_id', $d->id)->distinct()->count('subject');
        $uses = DB::table('discount_redemptions')->where('discount_id', $d->id)->count();
        $attrs = $d->getAttributes();

        return [
            'id' => $d->id, 'name' => $d->name, 'occasion' => $d->occasion, 'description' => $d->description,
            'percent' => (int) $d->percent, 'scope' => $d->scope, 'categories' => (array) ($d->category_slugs ?? []), 'bookIds' => (array) ($d->book_ids ?? []),
            'audience' => $d->audience, 'firstInstalls' => $d->first_installs, 'installWindowDays' => $d->install_window_days,
            'maxRedemptions' => $d->max_redemptions, 'startsAt' => Util::ms($d->starts_at), 'endsAt' => Util::ms($d->ends_at),
            'active' => (bool) $d->active, 'status' => $status, 'createdVia' => $d->created_via, 'createdAt' => Util::ms($d->created_at),
            'people' => $people, 'uses' => $uses,
            'remaining' => $d->max_redemptions === null ? null : max(0, $d->max_redemptions - $people),
            'installsCountedSoFar' => $d->audience === 'FIRST_INSTALLS'
                ? min((int) $d->first_installs, DB::table('analytics_installs')->where('first_seen_at', '>=', $d->starts_at->copy()->utc()->format('Y-m-d H:i:s.u'))->count())
                : null,
            'books' => $this->affectedBooks($d->scope, (array) ($d->category_slugs ?? []), (array) ($d->book_ids ?? [])),
            'summary' => $this->describe(['category_slugs' => $d->category_slugs, 'book_ids' => $d->book_ids, 'starts_at' => $d->starts_at, 'ends_at' => $d->ends_at] + $attrs), // decoded values win over the raw columns
        ];
    }

    /** Recent uses of a discount, newest first. */
    public function uses(string $id, int $limit = 100): array
    {
        $d = $this->find($id);
        $rows = DB::table('discount_redemptions')->where('discount_id', $d->id)->orderByDesc('id')->limit($limit)->get();
        $titles = Book::whereIn('id', $rows->pluck('book_id'))->pluck('title', 'id');

        return $rows->map(fn ($r) => [
            'subject' => $r->subject, 'installId' => $r->install_id, 'userId' => $r->user_id, 'bookId' => $r->book_id,
            'title' => $titles[$r->book_id] ?? null, 'orderId' => $r->order_id, 'before' => (int) $r->amount_before, 'after' => (int) $r->amount_after,
            'at' => Carbon::parse($r->created_at, 'UTC')->getTimestampMs(),
        ])->all();
    }

    /**
     * What a discount would do, without saving it: the books it covers (paid, published ones), who gets it and
     * the sentence that describes it. Used by the panel's preview and by the MCP tool before creating.
     */
    public function preview(array $in): array
    {
        $a = $this->normalize($in);

        return ['summary' => $this->describe($a), 'books' => $this->affectedBooks($a['scope'], (array) $a['category_slugs'], (array) $a['book_ids']), 'normalized' => [
            'percent' => $a['percent'], 'scope' => $a['scope'], 'categories' => $a['category_slugs'], 'bookIds' => $a['book_ids'], 'audience' => $a['audience'],
            'firstInstalls' => $a['first_installs'], 'installWindowDays' => $a['install_window_days'], 'maxRedemptions' => $a['max_redemptions'],
            'startsAt' => $a['starts_at']->copy()->setTimezone(self::timezone())->format('Y-m-d H:i'),
            'endsAt' => $a['ends_at']?->copy()->setTimezone(self::timezone())->format('Y-m-d H:i'), 'active' => $a['active'],
        ]];
    }

    /** @return array{count: int, sample: list<string>} published, paid books the discount reaches */
    private function affectedBooks(string $scope, array $categories, array $bookIds): array
    {
        $q = Book::where('origin', 'CATALOG')->where('status', 'PUBLISHED')->where('price_amount', '>', 0);
        if ($scope === 'CATEGORIES') {
            $q->whereHas('categories', fn ($c) => $c->whereIn('slug', $categories));
        } elseif ($scope === 'BOOKS') {
            $q->whereIn('id', $bookIds);
        }

        return ['count' => (clone $q)->count(), 'sample' => $q->orderBy('title')->limit(8)->pluck('title')->all()];
    }

    /** One Persian sentence: "۵۰٪ تخفیف روی کتاب‌های «انگیزشی» برای ۱۰۰ نفر اول، از ... تا ...". */
    public function describe(array $a): string
    {
        $fa = fn ($n) => strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
        $on = match ($a['scope']) {
            'CATEGORIES' => 'کتاب‌های دستهٔ «'.implode('»، «', Category::whereIn('slug', (array) $a['category_slugs'])->pluck('name_fa')->all() ?: (array) $a['category_slugs']).'»',
            'BOOKS' => $fa(count((array) $a['book_ids'])).' کتاب انتخاب‌شده',
            default => 'همهٔ کتاب‌های پولی',
        };
        $who = $a['audience'] === 'FIRST_INSTALLS'
            ? $fa($a['first_installs']).' نصب اول اپ (از شروع تخفیف)'.($a['install_window_days'] ? '، هرکدام تا '.$fa($a['install_window_days']).' روز پس از نصب' : '')
            : 'همه';
        $limit = $a['max_redemptions'] ? '، فقط برای '.$fa($a['max_redemptions']).' نفر اولی که استفاده کنند' : '';
        $tz = self::timezone();
        $from = $fa(Carbon::parse($a['starts_at'])->setTimezone($tz)->format('Y-m-d H:i'));
        $until = $a['ends_at'] ? ' تا '.$fa(Carbon::parse($a['ends_at'])->setTimezone($tz)->format('Y-m-d H:i')) : '، بدون تاریخ پایان';

        $what = (int) $a['percent'] >= 100 ? $on.' رایگان' : $fa($a['percent']).'٪ تخفیف روی '.$on;

        return $what.'، برای '.$who.$limit.'؛ از '.$from.$until.'.';
    }
}
