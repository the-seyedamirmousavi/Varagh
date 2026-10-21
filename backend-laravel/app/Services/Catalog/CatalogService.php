<?php

namespace App\Services\Catalog;

use App\Services\Commerce\DiscountService;
use App\Support\Sql;
use App\Models\Book;
use App\Models\BookAsset;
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

    public function __construct(private readonly BookPresenter $presenter, private readonly DiscountService $discounts)
    {
    }

    public function list(?string $query, ?string $categorySlug, ?string $author, ?string $format, ?bool $featured,
                         ?string $sort, int $page, int $size, ?string $viewer): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, self::MAX_PAGE_SIZE);
        $builder = $this->storeVisible(Book::query())->with('categories');
        $this->textMatches($builder, $query);
        if ($categorySlug !== null && trim($categorySlug) !== '') {
            $builder->whereIn('id', fn ($q) => $q->select('book_id')->from('book_categories')
                ->join('categories', 'categories.id', '=', 'book_categories.category_id')->where('categories.slug', $categorySlug));
        }
        if ($author !== null && trim($author) !== '') {
            $builder->whereRaw('lower(author) = ?', [mb_strtolower(trim($author))]);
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
        $this->order($builder, $sort);
        $total = (clone $builder)->count();
        $books = $builder->forPage($page + 1, $size)->get();

        return Util::page($this->withOwnership($books, $viewer), $page, $size, $total);
    }

    public function featured(int $limit, ?string $viewer): array
    {
        $books = $this->storeVisible(Book::query())->with('categories')->where('featured', true);
        $this->order($books, 'RECENT');

        return $this->withOwnership($books->limit(Util::clampSize($limit, self::MAX_PAGE_SIZE))->get(), $viewer);
    }

    public function recent(int $limit, ?string $viewer): array
    {
        $books = $this->storeVisible(Book::query())->with('categories');
        $this->order($books, 'RECENT');

        return $this->withOwnership($books->limit(Util::clampSize($limit, self::MAX_PAGE_SIZE))->get(), $viewer);
    }

    public function detail(string $id, ?string $viewer): array
    {
        $book = $this->visibleBook($id);
        $owned = $viewer === null ? null : Entitlement::where('user_id', $viewer)->where('book_id', $id)->where('status', 'ACTIVE')->exists();

        $detail = $this->presenter->detail($book, $owned);
        // A free book can be downloaded without an account, so the app needs the checksum to verify
        // the file before any purchase record exists. Paid books reveal it only to their owners.
        if ($book->has_pdf && ($book->price_amount === 0 || ($this->discounts->forViewer($book)['final'] ?? null) === 0)) {
            $asset = BookAsset::where('book_id', $book->id)->where('kind', 'PDF')->where('active', true)->first();
            if ($asset !== null) {
                $detail += ['pdfSizeBytes' => (int) $asset->size_bytes, 'pdfSha256' => $asset->sha256];
            }
        }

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

    /** @return list<array{name: string, bookCount: int}> */
    public function authors(): array
    {
        return $this->storeVisible(Book::query())->whereNotNull('author')->groupBy('author')->orderBy('author')
            ->select('author', DB::raw('count(*) as n'))->get()
            ->map(fn ($row) => ['name' => $row->author, 'bookCount' => (int) $row->n])->all();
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

    public function storeVisible(Builder $builder): Builder
    {
        return $builder->where('origin', 'CATALOG')->where('status', 'PUBLISHED');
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
        });
    }

    private function order(Builder $builder, ?string $sort): void
    {
        match ($sort ?? 'RECENT') {
            'TITLE' => $builder->orderBy('title')->orderBy('id'),
            'PRICE_ASC' => $builder->orderBy('price_amount')->orderBy('title')->orderBy('id'),
            'PRICE_DESC' => $builder->orderByDesc('price_amount')->orderBy('title')->orderBy('id'),
            default => $builder->orderByDesc('published_at')->orderBy('id'),
        };
    }

    private function withOwnership($books, ?string $viewer): array
    {
        $owned = $viewer !== null && $books->isNotEmpty()
            ? Entitlement::where('user_id', $viewer)->where('status', 'ACTIVE')->whereIn('book_id', $books->pluck('id'))->pluck('book_id')->flip()
            : collect();

        return $books->map(fn (Book $b) => $this->presenter->summary($b, $viewer === null ? null : $owned->has($b->id)))->values()->all();
    }
}
