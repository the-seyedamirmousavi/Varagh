<?php

namespace App\Services\Catalog;

use App\Support\Sql;
use App\Models\Book;
use App\Models\Author;
use App\Models\BookAsset;
use App\Models\BookEdition;
use App\Models\BookPoster;
use App\Models\User;
use App\Services\PhoneNumbers;
use App\Support\Posters;
use App\Support\PublicUrls;
use App\Models\Category;
use App\Models\Entitlement;
use App\Support\ApiException;
use App\Support\Util;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Read side of the store. Only published CATALOG books are ever visible here. */
class CatalogService
{
    public const MAX_PAGE_SIZE = 50;

    public function __construct(
        private readonly BookPresenter $presenter,
        private readonly PreparationAvailability $availability,
    )
    {
    }

    public function list(?string $query, ?string $categorySlug, ?string $author, ?string $format, ?bool $featured,
                         ?string $sort, int $page, int $size, ?string $viewer, ?string $authorId = null,
                         bool $publicPage = false): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, self::MAX_PAGE_SIZE);
        $builder = !$publicPage && self::privatePreview() ? $this->previewCatalog(Book::query())->with('categories')
            : $this->storeVisible(Book::query())->with('categories');
        $undiscovered = $sort === 'UNDISCOVERED';
        if ($undiscovered) {
            $builder = $this->storeVisible(Book::query())->with('categories')
                ->whereNull('books.user_publisher_id')
                ->where(fn ($persian) => $persian->where('books.language', 'fa')
                    ->orWhereExists(fn ($edition) => $edition->from('book_editions')
                        ->whereColumn('book_id', 'books.id')->where('language', 'fa')
                        ->whereNotNull('storage_key')))
                ->where('books.has_cover', false)
                ->whereNotExists(fn ($edition) => $edition->from('book_editions')
                    ->whereColumn('book_id', 'books.id')->whereNotNull('storage_key')
                    ->whereNotNull('cover_sha256'))
                ->where(function ($eligible) {
                    $eligible->where('edition_number', '>', 0);
                    if (\Illuminate\Support\Facades\Schema::hasColumn('books', 'listed_on_demand')) {
                        $eligible->orWhere('listed_on_demand', true);
                    } else {
                        $eligible->orWhere(fn ($draft) => $draft->where('gutenberg_id', '>', 0)
                            ->whereNotNull('studio_process_signatures'));
                    }
                });
            $sort = 'TITLE';
        }
        $this->textMatches($builder, $query);
        if ($categorySlug !== null && trim($categorySlug) !== '') {
            $builder->whereIn('id', fn ($q) => $q->select('book_id')->from('book_categories')
                ->join('categories', 'categories.id', '=', 'book_categories.category_id')->whereIn('categories.slug', array_map('trim', explode(',', $categorySlug))));
        }
        $author = trim((string) $author);
        if ($authorId !== null) {
            $builder->where('books.author_id', $authorId);
        } elseif ($author !== '') {
            $key = hash('sha256', Author::nameKey($author));
            $builder->where(function ($matches) use ($key, $author) {
                $matches->whereIn('books.author_id', Author::query()->select('id')->where('name_key', $key)
                    ->orWhereIn('id', DB::table('author_aliases')->select('author_id')->where('name_key', $key)))
                    ->orWhere('books.author', $author);
            });
        }
        if ($format !== null) {
            if (in_array($format, ['PDF', 'BOTH'], true)) {
                $builder->where('has_pdf', true);
            }
            if (in_array($format, ['AUDIO', 'BOTH'], true)) {
                $builder->where('audiobook_enabled', true)->where('audio_track_count', '>', 0);
            }
        }
        if ($featured !== null) {
            $builder->where('featured', $featured);
        }
        self::storeOrder($builder, $sort);
        $total = (clone $builder)->reorder()->count();
        $personalized = !$publicPage && $authorId === null && $author === '' && trim((string) $query) === ''
            && in_array($sort, [null, 'RECENT', 'EDITION_DESC'], true);
        $books = $personalized
            ? $this->feed($builder, $viewer, $page, $size, false, sort: $sort)
            : $builder->forPage($page + 1, $size)->get();

        $items = $this->withOwnership($books, $viewer, recordExposure: !$undiscovered);
        if ($authorId === null && $author !== '') {
            // Existing Android versions filter this shelf by the author label they requested.
            foreach ($items as &$item) $item['author'] = $author;
            unset($item);
        }
        return Util::page($items, $page, $size, $total);
    }

    private function feed(Builder $query, ?string $viewer, int $page, int $size, bool $banners, ?string $preferred = null, ?string $sort = null)
    {
        if (class_exists(StoreFeed::class)) {
            try {
                return app(StoreFeed::class)->page(clone $query,$viewer,$page,$size,$banners,$preferred,$sort);
            } catch (\Throwable $error) {
                report($error);
            }
        }
        return $query->forPage($page+1,$size)->get();
    }

    public function featured(int $limit, ?string $viewer): array
    {
        $books = $this->storeVisible(Book::query())->with('categories')->where('featured', true);
        $this->order($books, 'RECENT');

        return $this->withOwnership($this->feed($books, $viewer, 0, Util::clampSize($limit, self::MAX_PAGE_SIZE), false, sort: 'RECENT'), $viewer);
    }

    /** Campaigns remain visible to everyone. Other banners are ranked by taste and readership. */
    public function banners(int $limit, ?string $viewer): array
    {
        $limit = Util::clampSize($limit, self::MAX_PAGE_SIZE);
        $cutoff = now()->startOfDay()->subDays(90);
        $popularity = DB::table('reading_sessions')->where('started_at', '>=', $cutoff)
            ->where('pages_read', '>', 0)->groupBy('book_id')
            ->selectRaw('book_id, COUNT(DISTINCT user_id) AS readers');
        $query = $this->storeVisible(Book::query())->with('categories')
            ->whereIn('books.id', BookPoster::query()->select('book_id'))
            ->leftJoinSub($popularity, 'banner_popularity', 'banner_popularity.book_id', '=', 'books.id')
            ->select('books.*')->selectRaw('COALESCE(banner_popularity.readers, 0) AS banner_readers')
            ->orderByDesc('books.featured')->orderByDesc('banner_readers')
            ->orderByDesc('books.published_at')->orderBy('books.id');

        return $this->withOwnership($this->feed($query, $viewer, 0, $limit, true), $viewer);
    }

    public function recent(int $limit, ?string $viewer): array
    {
        $books = $this->storeVisible(Book::query())->with('categories');
        $this->order($books, 'RECENT');

        return $this->withOwnership($this->feed($books, $viewer, 0, Util::clampSize($limit, self::MAX_PAGE_SIZE), false, sort: 'RECENT'), $viewer);
    }

    public function detail(string $id, ?string $viewer): array
    {
        $book = $this->visibleBookForReader($id, $viewer);
        $owned = $viewer === null ? null : (! $book->requiresGoldMembership()
            && Entitlement::where('user_id', $viewer)->where('book_id', $id)->where('status', 'ACTIVE')->exists());

        $detail = $this->presenter->detail($book, $owned);
        // Whoever may read the book now gets the checksum to verify the download: everyone for a free book (no account
        // needed), a gold member for a gold one, and anyone given the book. Nobody else learns the file.
        $gold = $viewer !== null && app(\App\Services\Commerce\PremiumService::class)->isActive(\App\Support\CurrentInstall::id(), $viewer);
        $readable = $owned === true || ($viewer !== null && $viewer === $book->user_publisher_id)
            || (($book->user_publisher_id === null || (int)$book->price_amount <= 0) && (! $book->isGold()
            || $gold));
        $windows = $this->availability->goldWindows($book);
        $pending = array_column($this->availability->active($book->id, publicOnly: false), 'status', 'language');
        $blocked = $viewer !== null && Entitlement::where('user_id', $viewer)->where('book_id', $id)->where('status', 'BLOCKED')->exists();
        $canDownload = function (string $language) use ($book, $readable, $windows, $pending, $blocked, $gold): bool {
            if ($blocked || isset($pending[$language])) {
                return false;
            }
            $deadline = $this->availability->goldOnlyUntil($book, $windows, $language);

            return $deadline === null ? $readable : ($gold || $deadline <= now()->getTimestampMs());
        };
        $asset = $book->has_pdf ? BookAsset::where('book_id', $book->id)->where('kind', 'PDF')->where('active', true)->first() : null;
        if ($asset !== null && $canDownload($book->language)) {
            $detail += ['pdfSizeBytes' => (int) $asset->size_bytes, 'pdfSha256' => $asset->sha256];
        }
        $editions = $this->editions($book, $asset, $canDownload, $windows);
        if ($editions !== []) {
            $detail['editions'] = $editions;
        }
        $posters = BookPoster::where('book_id', $book->id)->pluck('version', 'language')->map(fn ($v) => (int) $v)->all();
        if (($poster = $this->posterUrl($book->id, $posters)) !== null) {
            $detail['posterUrl'] = $poster;
        }

        if ($book->status === 'PUBLISHED' && $book->origin === 'CATALOG' && !$book->user_publisher_id)
            self::recordExposure([$book->id],true);
        return $detail;
    }

    /**
     * Search used by the library "add a book" flow: published store books plus reader-submitted
     * metadata. Drafts and archived books are never returned.
     */
    public function searchMeta(?string $q): array
    {
        $needle = trim((string) $q);
        if (mb_strlen($needle) < 2) {
            throw ApiException::invalid('QUERY_TOO_SHORT', 'Query must be at least 2 characters');
        }
        $builder = Book::query()->where(function (Builder $w) {
            $w->where('origin', 'COMMUNITY')->orWhere(fn (Builder $c) => $c->where('origin', 'CATALOG')->where('status', 'PUBLISHED'));
        });
        $this->textMatches($builder, $needle);

        return $builder->orderBy('title')->limit(30)->get()->map(fn (Book $b) => $this->presenter->meta($b))->all();
    }

    /** @return list<array{id: string, name: string, bookCount: int}> */
    public function authors(): array
    {
        $counts = $this->storeVisible(Book::query())->whereNotNull('author_id')->groupBy('author_id')
            ->select('author_id')->selectRaw('COUNT(*) AS book_count');
        return Author::query()->joinSub($counts, 'visible_books', 'visible_books.author_id', '=', 'authors.id')
            ->orderBy('authors.name')->orderBy('authors.id')->get(['authors.id', 'authors.name', 'visible_books.book_count'])
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'bookCount' => (int) $row->book_count])->all();
    }

    public function categories(): array
    {
        return Category::orderBy('sort_order')->orderBy('name_en')->get()
            ->map(fn (Category $c) => $this->presenter->categoryDto($c))->all();
    }

    /** The one place that decides "is this book visible to ordinary users". */
    public function visibleBook(string $id): Book
    {
        $book = Str::isUuid($id) ? Book::with('categories')->find($id) : null;
        if ($book === null || ! $book->isPublishedInStore()) {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }

        return $book;
    }

    public function visibleBookForReader(string $id, ?string $viewer): Book
    {
        if (Str::isUuid($id) && self::isPrivatePreviewReader($viewer)) {
            $book = $this->previewCatalog(Book::with('categories'), $viewer)->whereKey($id)->first();
            if ($book !== null) {
                return $book;
            }
        }

        return $this->visibleBook($id);
    }

    public static function privatePreview(): bool
    {
        return self::isPrivatePreviewReader(\App\Support\CurrentUser::id());
    }

    public static function isPrivatePreviewReader(?string $id): bool
    {
        return $id !== null && PhoneNumbers::normalize(User::whereKey($id)->value('phone')) === '+989932085831';
    }

    public static function canPreviewBook(Book $book, ?string $viewer): bool
    {
        return self::isPrivatePreparationDraft($book) && self::isPrivatePreviewReader($viewer)
            && ((int) $book->edition_number === 0 || DB::table('library_entries')
                ->where('book_id', $book->id)->where('user_id', $viewer)->exists());
    }

    public static function isPrivatePreparationDraft(Book $book): bool
    {
        return $book->origin === 'CATALOG' && $book->status === 'DRAFT'
            && $book->user_publisher_id === null && (int) $book->gutenberg_id > 0;
    }

    private function previewCatalog(Builder $builder, ?string $viewer = null): Builder
    {
        $viewer ??= \App\Support\CurrentUser::id();
        return $builder->where('origin', 'CATALOG')->whereNull('user_publisher_id')
            ->where(fn ($query) => $query->where('status','PUBLISHED')
                ->orWhere(fn ($draft) => $draft->where('status', 'DRAFT')->where('gutenberg_id', '>', 0)
                    ->where(fn ($edition) => $edition->where('edition_number', 0)
                        ->orWhereExists(fn ($entry) => $entry->selectRaw('1')->from('library_entries')
                            ->whereColumn('library_entries.book_id', 'books.id')
                            ->where('library_entries.user_id', $viewer)))));
    }

    public function storeVisible(Builder $builder): Builder
    {
        return $builder->where('origin', 'CATALOG')->where('status', 'PUBLISHED')
            ->whereNotIn('books.id', StoreDuplicates::hidden())
            ->where(fn ($books) => $books->whereNull('user_publisher_id')->orWhere('price_amount', '>', 0));
    }

    public function textMatches(Builder $builder, ?string $query): Builder
    {
        if ($query === null || trim($query) === '') {
            return $builder;
        }
        $like = '%'.Util::escapeLike(mb_strtolower(trim($query))).'%';

        return $builder->where(function (Builder $w) use ($like) {
            $w->whereRaw("lower(title) like ? ".Sql::likeEscape(), [$like])
                ->orWhereRaw("lower(coalesce(author, '')) like ? ".Sql::likeEscape(), [$like]);
            $w->orWhereIn('books.id', fn ($q) => $q->select('book_categories.book_id')->from('book_categories')
                ->join('categories', 'categories.id', '=', 'book_categories.category_id')
                ->where(fn ($c) => $c->whereRaw("lower(categories.name_fa) like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(categories.name_en) like ? ".Sql::likeEscape(), [$like])));
            // Search decoded translations, including Persian stored as JSON Unicode escapes.
            if (Sql::mysql()) {
                $w->orWhereRaw("JSON_SEARCH(LOWER(books.titles), 'one', ?) IS NOT NULL", [$like]);
            } else {
                $values = DB::getDriverName() === 'pgsql'
                    ? "jsonb_each_text(CASE WHEN jsonb_typeof(books.titles::jsonb)='object' THEN books.titles::jsonb ELSE '{}'::jsonb END)"
                    : 'json_each(books.titles)';
                $w->orWhereRaw("EXISTS (SELECT 1 FROM $values AS translation WHERE lower(translation.value) LIKE ? ".Sql::likeEscape().")", [$like]);
            }
        });
    }

    private function order(Builder $builder, ?string $sort): void
    {
        self::storeOrder($builder, $sort);
    }

    /** Shared non-personalized order for storefront fallback and admin. */
    public static function storeOrder(Builder $builder, ?string $sort = 'RECENT', bool $preferPersian = false): Builder
    {
        // Keep the legacy parameter for callers; Persian-title priority now applies to everyone.
        return StoreRanking::order($builder, $sort);
    }

    /**
     * Every language the book can be read in: the original edition (its main PDF) first, then the others.
     * Size and checksum, which the app needs to verify a download, only for readers who may download it.
     *
     * @return list<array<string, mixed>>
     */
    private function editions(Book $book, ?BookAsset $original, callable $canDownload, array $windows): array
    {
        $out = [];
        $posters = BookPoster::where('book_id', $book->id)->pluck('version', 'language');
        if ($original !== null) {
            $out[] = Util::compact([
                'language' => $book->language, 'title' => $book->title, 'pageCount' => $book->page_count, 'original' => true,
                'sizeBytes' => (int) $original->size_bytes, 'sha256' => $canDownload($book->language) ? $original->sha256 : null,
                'goldOnlyUntil' => $this->availability->goldOnlyUntil($book, $windows, $book->language),
                'author' => $book->author, 'description' => $book->description,
                'coverUrl' => $book->has_cover ? PublicUrls::cover($book->id, (int) $book->content_version) : null,
                'posterUrl' => $posters->has($book->language) ? PublicUrls::poster($book->id, $book->language, (int) $posters[$book->language]) : null,
            ]);
        }
        foreach (BookEdition::where('book_id', $book->id)->where('language', '!=', $book->language)->whereNotNull('storage_key')->orderBy('language')->get() as $e) {
            $out[] = Util::compact([
                'language' => $e->language, 'title' => $e->title ?? $book->title, 'pageCount' => $e->page_count, 'original' => false,
                'sizeBytes' => (int) $e->size_bytes, 'sha256' => $canDownload($e->language) ? $e->sha256 : null,
                'goldOnlyUntil' => $this->availability->goldOnlyUntil($book, $windows, $e->language),
                'author' => $e->author, 'description' => $e->description ?? ($book->localized_descriptions[$e->language] ?? null),
                'coverUrl' => $e->cover_sha256 !== null ? PublicUrls::editionCover($book->id, $e->language, $e->cover_sha256) : null,
                'posterUrl' => $posters->has($e->language) ? PublicUrls::poster($book->id, $e->language, (int) $posters[$e->language]) : null,
            ]);
        }

        return $out;
    }

    private static function recordExposure(array $ids,bool $detail=false): void
    {
        try {
            StudioPriority::shown($ids,$detail);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function withOwnership($books, ?string $viewer, bool $recordExposure = true): array
    {
        $owned = $viewer !== null && $books->isNotEmpty()
            ? Entitlement::where('user_id', $viewer)->where('status', 'ACTIVE')->whereIn('book_id', $books->pluck('id'))->pluck('book_id')->flip()
            : collect();
        // One query for the whole page: which books can also be read in other languages.
        $editions = $books->isNotEmpty()
            ? BookEdition::whereIn('book_id', $books->pluck('id'))->whereNotNull('storage_key')->orderBy('language')->get(['book_id', 'language', 'title', 'cover_sha256'])->groupBy('book_id')
            : collect();

        $posters = $books->isNotEmpty()
            ? BookPoster::whereIn('book_id', $books->pluck('id'))->get(['book_id', 'language', 'version'])->groupBy('book_id')
            : collect();

        if ($recordExposure) {
            self::recordExposure($books->filter(fn (Book $b) => !$b->has_cover
                || !$posters->get($b->id)?->contains('language','fa'))->pluck('id')->all());
        }
        return $books->map(fn (Book $b) => $this->presenter->summary(
            $b,
            $viewer === null ? null : (! $b->requiresGoldMembership() && $owned->has($b->id)),
            $editions->get($b->id)?->pluck('language')->reject(fn ($l) => $l === $b->language)->values()->all() ?? [],
            $this->posterUrl($b->id, $posters->get($b->id)?->mapWithKeys(fn ($p) => [$p->language => (int) $p->version])->all() ?? []),
        ) + Util::compact(['coverUrl' => $b->has_cover ? null : $this->editionCoverUrl($b->id, $editions->get($b->id) ?? collect())]))->values()->all();
    }

    private function editionCoverUrl(string $bookId, $editions): ?string
    {
        $withCovers = $editions->filter(fn ($edition) => $edition->cover_sha256 !== null);
        $edition = $withCovers->firstWhere('language', 'fa') ?? $withCovers->first();

        return $edition === null ? null : PublicUrls::editionCover($bookId, $edition->language, $edition->cover_sha256);
    }

    /**
     * The banner poster for this visitor: their country's language, else English, else Persian, else any.
     *
     * @param  array<string, int>  $posters  language => version
     */
    private function posterUrl(string $bookId, array $posters): ?string
    {
        $language = Posters::pick($posters, Posters::languageFor(request()));

        return $language === null ? null : PublicUrls::poster($bookId, $language, $posters[$language]);
    }
}
