<?php

namespace App\Services\Admin;

use App\Support\Sql;
use App\Models\AudioTrack;
use App\Models\Book;
use App\Models\BookAsset;
use App\Models\BookEdition;
use App\Models\BookPoster;
use App\Models\Category;
use App\Services\AuditService;
use App\Services\Catalog\CatalogService;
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
            $this->audit->admin($adminId, 'BOOK_UPDATED', 'Book', $id, "access={$book->access}");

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
        CatalogService::storeOrder($query, 'RECENT'); // the admin sees books in the order readers see them
        $total = (clone $query)->count();

        return Util::page($query->forPage($page + 1, $size)->get()->map(fn (Book $b) => $this->view($b))->all(), $page, $size, $total);
    }

    /**
     * Moves a catalog book in the store order: to the very top, or one place up or down (a swap with its neighbour).
     * The first move gives every catalog book a place (1..N in the current store order) so swaps are well defined.
     * The book's version is not bumped: its content did not change.
     *
     * @return array{id: string, title: string, position: int, moved: bool}
     */
    public function move(string $id, string $direction, ?string $adminId = null): array
    {
        if (! in_array($direction, ['top', 'up', 'down'], true)) {
            throw ApiException::invalid('INVALID_DIRECTION', 'direction must be top, up or down');
        }
        $book = $this->require($id);

        return DB::transaction(function () use ($book, $direction, $adminId) {
            $rows = CatalogService::storeOrder(Book::where('origin', 'CATALOG')->lockForUpdate(), 'RECENT')
                ->get(['id', 'sort_order'])->all();
            if (collect($rows)->contains(fn (Book $b) => $b->sort_order === null)) {
                foreach ($rows as $i => $row) {
                    DB::table('books')->where('id', $row->id)->update(['sort_order' => $i + 1]);
                    $row->sort_order = $i + 1;
                }
            }
            $ids = array_map(fn (Book $b) => $b->id, $rows);
            $index = array_search($book->id, $ids, true);
            $moved = false;
            if ($direction === 'top') {
                if ($index > 0) {
                    $min = min(array_map(fn (Book $b) => (int) $b->sort_order, $rows));
                    DB::table('books')->where('id', $book->id)->update(['sort_order' => $min - 1]);
                    array_splice($ids, $index, 1);
                    array_unshift($ids, $book->id);
                    $moved = true;
                }
            } else {
                $other = $direction === 'up' ? $index - 1 : $index + 1;
                if ($other >= 0 && $other < count($rows)) {
                    $mine = $rows[$index]->sort_order;
                    $theirs = $rows[$other]->sort_order;
                    if ($mine === $theirs) { // an equal place (set by hand elsewhere) cannot be swapped; step past it
                        $theirs = $direction === 'up' ? $mine - 1 : $mine + 1;
                    }
                    DB::table('books')->where('id', $book->id)->update(['sort_order' => $theirs]);
                    DB::table('books')->where('id', $rows[$other]->id)->update(['sort_order' => $mine]);
                    [$ids[$index], $ids[$other]] = [$ids[$other], $ids[$index]];
                    $moved = true;
                }
            }
            $position = array_search($book->id, $ids, true) + 1;
            if ($moved && $adminId !== null) {
                $this->audit->admin($adminId, 'BOOK_MOVED', 'Book', $book->id, "direction={$direction} position={$position}");
            }

            return ['id' => $book->id, 'title' => $book->title, 'position' => $position, 'moved' => $moved];
        });
    }

    public function publish(string $adminId, string $id): array
    {
        return DB::transaction(function () use ($adminId, $id) {
            $book = $this->require($id);
            if (! $this->hasPublishableContent($book)) {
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
            $editions = BookEdition::where('book_id', $id)->get(['storage_key', 'cover_storage_key']);
            $keys = array_merge($keys, $editions->pluck('storage_key')->all(),
                $editions->pluck('cover_storage_key')->filter()->all());
            $keys = array_merge($keys, BookPoster::where('book_id', $id)->pluck('storage_key')->all());
            $book->delete();
            $this->audit->admin($adminId, 'BOOK_DELETED', 'Book', $id, 'title='.$book->title);

            return $keys;
        });
        foreach ($keys as $key) {
            $this->storage->delete($key);
        }
    }

    /**
     * Makes several books free for everyone (FREE) or for gold members only (GOLD).
     *
     * @param  list<string>  $ids
     * @return list<array{id: string, title: string, access: string}>
     */
    public function setAccess(string $adminId, array $ids, string $access): array
    {
        $access = strtoupper($access);
        if ($ids === []) {
            throw ApiException::invalid('NO_BOOKS', 'Choose at least one book');
        }
        if (! in_array($access, ['FREE', 'GOLD'], true)) {
            throw ApiException::invalid('INVALID_ACCESS', 'access must be FREE or GOLD');
        }

        return DB::transaction(function () use ($adminId, $ids, $access) {
            $changed = [];
            foreach (array_values(array_unique($ids)) as $id) {
                $book = $this->require($id);
                $book->access = $access;
                $this->touch($book);
                $changed[] = ['id' => $book->id, 'title' => $book->title, 'access' => $access];
            }
            $this->audit->admin($adminId, 'BOOKS_ACCESS_SET', 'Book', null, "access={$access} count=".count($changed));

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
        if (array_key_exists('gutenbergId', $r)) {
            $book->gutenberg_id = $r['gutenbergId'];
        }
        $book->page_count = $r['pageCount'] ?? null;
        if (array_key_exists('access', $r) || $creating) {
            $access = strtoupper((string) ($r['access'] ?? 'FREE'));
            if (! in_array($access, ['FREE', 'GOLD'], true)) {
                throw ApiException::invalid('INVALID_ACCESS', 'access must be FREE or GOLD');
            }
            $book->access = $access;
        }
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

    private function hasPublishableContent(Book $book): bool
    {
        return $book->has_pdf || $book->audiobookAvailable()
            || BookEdition::where('book_id', $book->id)->whereNotNull('storage_key')->where('storage_key', '<>', '')->exists();
    }

    /** A published book must retain readable or playable content. */
    private function guardPublishedHasContent(Book $book): void
    {
        if ($book->status === 'PUBLISHED' && ! $this->hasPublishableContent($book)) {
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
        $editions = BookEdition::where('book_id', $b->id)->orderBy('language')->get()->map(fn (BookEdition $e) => Util::compact([
            'language' => $e->language, 'title' => $e->title, 'pageCount' => $e->page_count,
            'sizeBytes' => (int) $e->size_bytes, 'sha256' => $e->sha256, 'version' => (int) $e->version,
        ]))->all();

        return Util::compact([
            'id' => $b->id,
            'title' => $b->title,
            'author' => $b->author,
            'description' => $b->description,
            'localizedDescriptions' => (object) ($b->localized_descriptions ?? []),
            'studioProcessSignatures' => array_values($b->studio_process_signatures ?? []),
            'language' => $b->language,
            'pageCount' => $b->page_count,
            'sourceLanguages' => $b->source_languages ?? [],
            'editionNumber' => (int) $b->edition_number,
            'gutenbergId' => $b->gutenberg_id === null ? null : (int) $b->gutenberg_id,
            'status' => $b->status,
            'access' => $b->access ?? 'FREE',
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
            'editions' => $editions,
            'posters' => BookPoster::where('book_id', $b->id)->orderBy('language')->get()
                ->map(fn (BookPoster $p) => ['language' => $p->language, 'version' => (int) $p->version, 'sizeBytes' => (int) $p->size_bytes])->all(),
        ]);
    }

    private function blankToNull(?string $s): ?string
    {
        return $s === null || trim($s) === '' ? null : trim($s);
    }
}
