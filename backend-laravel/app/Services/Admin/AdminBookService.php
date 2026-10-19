<?php

namespace App\Services\Admin;

use App\Support\Sql;
use App\Models\AudioTrack;
use App\Models\Book;
use App\Models\BookAsset;
use App\Models\Category;
use App\Services\AuditService;
use App\Services\Storage\StorageService;
use App\Support\ApiException;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Catalog management for administrators. Every mutation is audited. */
class AdminBookService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly StorageService $storage,
    ) {
    }

    public function create(string $adminId, array $request): array
    {
        return DB::transaction(function () use ($adminId, $request) {
            $book = new Book(['origin' => 'CATALOG', 'status' => 'DRAFT']);
            $this->apply($book, $request, true);
            $book->save();
            $this->applyRelations($book, $request);
            $this->audit->admin($adminId, 'BOOK_CREATED', 'Book', $book->id, 'title='.$book->title);

            return $this->view($book->refresh());
        });
    }

    public function update(string $adminId, string $id, array $request): array
    {
        return DB::transaction(function () use ($adminId, $id, $request) {
            $book = $this->require($id);
            $this->apply($book, $request, false);
            $this->applyRelations($book, $request);
            $this->guardPublishedHasContent($book);
            $this->touch($book);
            $this->audit->admin($adminId, 'BOOK_UPDATED', 'Book', $id, "price={$book->price_amount} {$book->price_currency}");

            return $this->view($book->refresh());
        });
    }

    public function get(string $id): array
    {
        return $this->view($this->require($id));
    }

    public function list(?string $q, ?string $status, int $page, int $size): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, 100);
        $query = Book::where('origin', 'CATALOG');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($q !== null && trim($q) !== '') {
            $like = '%'.Util::escapeLike(mb_strtolower(trim($q))).'%';
            $query->where(function ($w) use ($like) {
                $w->whereRaw("lower(title) like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(coalesce(author, '')) like ? ".Sql::likeEscape(), [$like]);
            });
        }
        $query->orderByDesc('updated_at')->orderBy('id');
        $total = (clone $query)->count();

        return Util::page($query->forPage($page + 1, $size)->get()->map(fn (Book $b) => $this->view($b))->all(), $page, $size, $total);
    }

    public function publish(string $adminId, string $id): array
    {
        return DB::transaction(function () use ($adminId, $id) {
            $book = $this->require($id);
            if (! $book->has_pdf && ! $book->audiobookAvailable()) {
                throw ApiException::conflict('BOOK_HAS_NO_CONTENT',
                    'Upload a PDF or enable an audiobook with at least one track before publishing');
            }
            $book->status = 'PUBLISHED';
            $book->published_at ??= Carbon::now();
            $this->touch($book);
            $this->audit->admin($adminId, 'BOOK_PUBLISHED', 'Book', $id);

            return $this->view($book);
        });
    }

    /** Unpublished books vanish from the store; readers who bought them keep their access. */
    public function unpublish(string $adminId, string $id): array
    {
        return $this->setStatus($adminId, $id, 'DRAFT', 'BOOK_UNPUBLISHED');
    }

    public function archive(string $adminId, string $id): array
    {
        return $this->setStatus($adminId, $id, 'ARCHIVED', 'BOOK_ARCHIVED');
    }

    private function setStatus(string $adminId, string $id, string $status, string $action): array
    {
        return DB::transaction(function () use ($adminId, $id, $status, $action) {
            $book = $this->require($id);
            $book->status = $status;
            $this->touch($book);
            $this->audit->admin($adminId, $action, 'Book', $id);

            return $this->view($book);
        });
    }

    public function setAudiobookEnabled(string $adminId, string $id, bool $enabled): array
    {
        return DB::transaction(function () use ($adminId, $id, $enabled) {
            $book = $this->require($id);
            $book->audiobook_enabled = $enabled;
            $this->guardPublishedHasContent($book);
            $this->touch($book);
            $this->audit->admin($adminId, 'AUDIOBOOK_TOGGLED', 'Book', $id, 'enabled='.($enabled ? 'true' : 'false'));

            return $this->view($book);
        });
    }

    /** Only books nobody ever bought can be deleted; otherwise archive them. */
    public function delete(string $adminId, string $id): void
    {
        $keys = DB::transaction(function () use ($adminId, $id) {
            $book = $this->require($id);
            if (DB::table('orders')->where('book_id', $id)->exists() || DB::table('entitlements')->where('book_id', $id)->exists()) {
                throw ApiException::conflict('BOOK_HAS_PURCHASES', 'This book has orders; archive it instead of deleting');
            }
            $keys = BookAsset::where('book_id', $id)->pluck('storage_key')->all();
            $keys = array_merge($keys, AudioTrack::where('book_id', $id)->pluck('storage_key')->all());
            $book->delete();
            $this->audit->admin($adminId, 'BOOK_DELETED', 'Book', $id, 'title='.$book->title);

            return $keys;
        });
        foreach ($keys as $key) {
            $this->storage->delete($key);
        }
    }

    /**
     * Prices several books at once. mode SET gives them all [$amount]; FREE makes them free; PERCENT raises
     * (positive) or lowers (negative) each current price by [$percent]. Open orders at the old price are
     * replaced the next time the reader asks to buy, so nobody can pay a price that no longer exists.
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, title: string, priceAmount: int, priceCurrency: string}>
     */
    public function setPrices(string $adminId, array $ids, string $mode, ?int $amount, ?float $percent, ?string $currency): array
    {
        if ($ids === []) {
            throw ApiException::invalid('NO_BOOKS', 'Choose at least one book');
        }
        if ($mode === 'SET' && ($amount === null || $amount < 0)) {
            throw ApiException::invalid('INVALID_PRICE', 'Enter a price of zero or more');
        }
        if ($mode === 'PERCENT' && ($percent === null || $percent <= -100 || $percent > 1000)) {
            throw ApiException::invalid('INVALID_PERCENT', 'The change must be more than -100% and at most 1000%');
        }
        if (! in_array($mode, ['SET', 'FREE', 'PERCENT'], true)) {
            throw ApiException::invalid('INVALID_MODE', 'Unknown pricing mode');
        }

        return DB::transaction(function () use ($adminId, $ids, $mode, $amount, $percent, $currency) {
            $changed = [];
            foreach (array_values(array_unique($ids)) as $id) {
                $book = $this->require($id);
                $book->price_amount = match ($mode) {
                    'FREE' => 0,
                    'SET' => (int) $amount,
                    default => max(0, (int) round($book->price_amount * (1 + $percent / 100))),
                };
                if ($currency !== null && $currency !== '') {
                    $book->price_currency = $currency;
                }
                $this->touch($book);
                $changed[] = ['id' => $book->id, 'title' => $book->title, 'priceAmount' => (int) $book->price_amount, 'priceCurrency' => $book->price_currency];
            }
            $this->audit->admin($adminId, 'BOOKS_REPRICED', 'Book', null, "mode={$mode} count=".count($changed));

            return $changed;
        });
    }

    // ---------------------------------------------------------------- categories

    public function createCategory(string $adminId, array $request): Category
    {
        return DB::transaction(function () use ($adminId, $request) {
            if (Category::where('slug', $request['slug'])->exists()) {
                throw ApiException::conflict('CATEGORY_EXISTS', 'A category with this slug exists');
            }
            $c = Category::create([
                'slug' => $request['slug'], 'name_fa' => $request['nameFa'], 'name_en' => $request['nameEn'],
                'sort_order' => $request['sortOrder'] ?? 0,
            ]);
            $this->audit->admin($adminId, 'CATEGORY_CREATED', 'Category', $c->id, $request['slug']);

            return $c;
        });
    }

    public function updateCategory(string $adminId, string $id, array $request): Category
    {
        return DB::transaction(function () use ($adminId, $id, $request) {
            $c = (Str::isUuid($id) ? Category::find($id) : null) ?? throw ApiException::notFound('CATEGORY_NOT_FOUND', 'Category not found');
            if (Category::where('slug', $request['slug'])->where('id', '!=', $id)->exists()) {
                throw ApiException::conflict('CATEGORY_EXISTS', 'A category with this slug exists');
            }
            $c->slug = $request['slug'];
            $c->name_fa = $request['nameFa'];
            $c->name_en = $request['nameEn'];
            if (isset($request['sortOrder'])) {
                $c->sort_order = $request['sortOrder'];
            }
            $c->save();
            $this->audit->admin($adminId, 'CATEGORY_UPDATED', 'Category', $id, $request['slug']);

            return $c;
        });
    }

    public function deleteCategory(string $adminId, string $id): void
    {
        DB::transaction(function () use ($adminId, $id) {
            $c = (Str::isUuid($id) ? Category::find($id) : null) ?? throw ApiException::notFound('CATEGORY_NOT_FOUND', 'Category not found');
            try {
                $c->delete();
            } catch (QueryException) { // books still use it
                throw ApiException::conflict('CATEGORY_IN_USE', 'Books still use this category');
            }
            $this->audit->admin($adminId, 'CATEGORY_DELETED', 'Category', $id, $c->slug);
        });
    }

    // ---------------------------------------------------------------- shared helpers

    public function require(string $id): Book
    {
        $book = Str::isUuid($id) ? Book::with('categories')->find($id) : null;
        if ($book === null || $book->origin !== 'CATALOG') {
            throw ApiException::notFound('BOOK_NOT_FOUND', 'Book not found');
        }

        return $book;
    }

    public function touch(Book $book): void
    {
        $book->version = (int) $book->version + 1;
        $book->updated_at = Carbon::now();
        $book->save();
    }

    private function apply(Book $book, array $r, bool $creating): void
    {
        $book->title = trim($r['title']);
        $book->author = $this->blankToNull($r['author'] ?? null);
        $book->description = $this->blankToNull($r['description'] ?? null);
        if (isset($r['language'])) {
            $book->language = $r['language'];
        } elseif ($creating) {
            $book->language = 'fa';
        }
        $book->page_count = $r['pageCount'] ?? null;
        $book->price_amount = (int) $r['priceAmount'];
        $book->price_currency = $r['priceCurrency'] ?? ($creating ? config('varagh.store.default_currency') : $book->price_currency);
        if (isset($r['featured'])) {
            $book->featured = (bool) $r['featured'];
        }
        if (isset($r['audiobookEnabled'])) {
            $book->audiobook_enabled = (bool) $r['audiobookEnabled'];
        }
        $book->refreshNormalizedKey();
        if ($creating) {
            $book->audiobook_enabled ??= false;
        }
    }

    /** Categories and tags live in their own tables, so they are written once the book row exists. */
    private function applyRelations(Book $book, array $r): void
    {
        if (isset($r['categories'])) {
            $slugs = array_values(array_unique($r['categories']));
            $found = $slugs === [] ? collect() : Category::whereIn('slug', $slugs)->get();
            if ($found->count() !== count($slugs)) {
                $missing = array_diff($slugs, $found->pluck('slug')->all());
                sort($missing);
                throw ApiException::invalid('UNKNOWN_CATEGORY', 'Unknown category: '.implode(', ', $missing));
            }
            $book->categories()->sync($found->pluck('id')->all());
        }
        if (isset($r['tags'])) {
            $book->replaceTags(array_values(array_filter(array_map(fn ($t) => mb_strtolower(trim($t)), $r['tags']), fn ($t) => $t !== '')));
        }
    }

    /** A published book must keep something to sell. */
    private function guardPublishedHasContent(Book $book): void
    {
        if ($book->status === 'PUBLISHED' && ! $book->has_pdf && ! $book->audiobookAvailable()) {
            throw ApiException::conflict('BOOK_WOULD_HAVE_NO_CONTENT',
                'A published book needs a PDF or an available audiobook; unpublish it first');
        }
    }

    public function view(Book $b): array
    {
        $b->loadMissing('categories');
        $pdf = BookAsset::where('book_id', $b->id)->where('kind', 'PDF')->where('active', true)->first();
        $tracks = AudioTrack::with('chapters')->where('book_id', $b->id)->orderBy('position')->get()->map(fn (AudioTrack $t) => [
            'id' => $t->id, 'position' => $t->position, 'title' => $t->title, 'durationMs' => (int) $t->duration_ms,
            'sizeBytes' => (int) $t->size_bytes, 'contentType' => $t->content_type, 'sha256' => $t->sha256,
            'chapters' => $t->chapters->map(fn ($c) => ['title' => $c->title, 'startMs' => (int) $c->start_ms])->all(),
        ])->all();
        $categories = $b->categories->pluck('slug')->sort()->values()->all();

        return Util::compact([
            'id' => $b->id,
            'title' => $b->title,
            'author' => $b->author,
            'description' => $b->description,
            'language' => $b->language,
            'pageCount' => $b->page_count,
            'status' => $b->status,
            'priceAmount' => (int) $b->price_amount,
            'priceCurrency' => $b->price_currency,
            'featured' => (bool) $b->featured,
            'audiobookEnabled' => (bool) $b->audiobook_enabled,
            'audiobookAvailable' => $b->audiobookAvailable(),
            'hasPdf' => (bool) $b->has_pdf,
            'hasCover' => (bool) $b->has_cover,
            'audioTrackCount' => (int) $b->audio_track_count,
            'audioTotalDurationMs' => (int) $b->audio_total_duration_ms,
            'contentVersion' => (int) $b->content_version,
            'categories' => $categories,
            'tags' => $b->tagNames(),
            'createdAt' => Util::ms($b->created_at),
            'updatedAt' => Util::ms($b->updated_at),
            'publishedAt' => Util::ms($b->published_at),
            'version' => (int) $b->version,
            'pdf' => $pdf === null ? null : ['sizeBytes' => (int) $pdf->size_bytes, 'sha256' => $pdf->sha256, 'contentType' => $pdf->content_type, 'version' => (int) $pdf->version],
            'tracks' => $tracks,
        ]);
    }

    private function blankToNull(?string $s): ?string
    {
        return $s === null || trim($s) === '' ? null : trim($s);
    }
}
