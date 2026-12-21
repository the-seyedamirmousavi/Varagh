<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Services\Catalog\LocalizedBookPresenter;
use Illuminate\Support\Facades\DB;

class Book extends BaseModel
{
    protected $casts = [
        'page_count' => 'integer', 'price_amount' => 'integer', 'audiobook_enabled' => 'boolean',
        'audio_track_count' => 'integer', 'audio_total_duration_ms' => 'integer', 'has_pdf' => 'boolean',
        'has_cover' => 'boolean', 'content_version' => 'integer', 'featured' => 'boolean',
        'published_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'version' => 'integer',
        'sort_order' => 'integer', 'edition_number' => 'integer', 'gold_only_until' => 'datetime', 'titles' => 'array', 'source_languages' => 'array',
        'localized_descriptions' => 'array', 'studio_process_signatures' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (Book $book): void {
            if (! $book->exists || $book->isDirty(['author', 'studio_process_signatures'])) {
                $localized = LocalizedBookPresenter::persianAuthor($book->author, $book->studio_process_signatures ?? []);
                $book->author_id = Author::idFor($book->author, $localized);
            }
            if ($book->isEditionZeroCatalogBook()) {
                $book->access = 'GOLD';
            }
            if (! $book->exists || $book->isDirty(['title', 'language'])) {
                $titles = $book->titles ?? [];
                $titles[$book->language ?: 'fa'] = $book->title;
                $book->titles = $titles;
            }
        });
    }

    public function localizedTitles(): array
    {
        $titles = $this->titles ?? [];
        $titles[$this->language ?: 'fa'] = $this->title;

        return $titles;
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'book_categories', 'book_id', 'category_id');
    }

    public function writer(): BelongsTo
    {
        return $this->belongsTo(Author::class, 'author_id');
    }

    /** @return list<string> sorted */
    public function tagNames(): array
    {
        $tags = DB::table('book_tags')->where('book_id', $this->id)->pluck('tag')->all();
        sort($tags);

        return $tags;
    }

    /** @param  list<string>  $tags */
    public function replaceTags(array $tags): void
    {
        DB::table('book_tags')->where('book_id', $this->id)->delete();
        foreach (array_values(array_unique($tags)) as $tag) {
            DB::table('book_tags')->insert(['book_id' => $this->id, 'tag' => $tag]);
        }
    }

    public function audiobookAvailable(): bool
    {
        return $this->audiobook_enabled && $this->audio_track_count > 0;
    }

    public function isPublishedInStore(): bool
    {
        return $this->origin === 'CATALOG' && $this->status === 'PUBLISHED';
    }

    public function refreshNormalizedKey(): void
    {
        $this->normalized_key = self::normalize($this->title).'|'.self::normalize($this->author);
    }

    public static function normalize(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $folded = \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value;
        $folded = mb_strtolower($folded, 'UTF-8');
        $folded = str_replace(["\u{064A}", "\u{0643}"], ["\u{06CC}", "\u{06A9}"], $folded); // Arabic yeh/kaf -> Persian
        $folded = trim((string) preg_replace('/[!-\/:-@\[-`{-~\p{M}\s]+/u', ' ', $folded));

        return mb_substr($folded, 0, 250, 'UTF-8');
    }

    /** For gold members only (otherwise free for everyone). */
    public function requiresPurchase(): bool
    {
        return $this->user_publisher_id !== null && $this->price_amount > 0;
    }

    public function isGold(): bool
    {
        return $this->access === 'GOLD' || $this->requiresGoldMembership();
    }

    public function requiresGoldMembership(): bool
    {
        return $this->isEditionZeroCatalogBook() || ($this->gold_only_until?->isFuture() ?? false);
    }

    public function isEditionZeroCatalogBook(): bool
    {
        return $this->origin === 'CATALOG' && $this->user_publisher_id === null && $this->edition_number === 0;
    }

    public function sourceLanguageCodes(): array
    {
        return $this->source_languages ?: [$this->language];
    }
}
