<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Models\Category;
use App\Support\PublicUrls;
use App\Support\Util;

/** Entity to API-shape mapping. Categories must be loaded (or are loaded lazily). */
class BookPresenter
{
    public function __construct()
    {
    }

    /**
     * @param  list<string>  $otherLanguages  editions besides the original; "languages" is listed only when there are some
     */
    public function summary(Book $b, ?bool $owned, array $otherLanguages = [], ?string $posterUrl = null): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $this->title($b),
            'author' => $b->author,
            'authorId' => $b->author_id,
            'coverUrl' => $this->coverUrl($b),
            ...$this->pricing($b),
            'hasPdf' => (bool) $b->has_pdf,
            'hasAudiobook' => $b->audiobookAvailable(),
            'audioDurationMs' => $b->audiobookAvailable() ? $b->audio_total_duration_ms : 0,
            'featured' => (bool) $b->featured,
            'categories' => $this->categories($b),
            'publishedAt' => Util::ms($b->published_at),
            'owned' => $owned,
            'rating' => ($b->rating_count ?? 0) > 0 ? round($b->rating_sum / $b->rating_count, 1) : null,
            'ratingCount' => (int) ($b->rating_count ?? 0),
            'languages' => $otherLanguages === [] ? null : array_values(array_unique([$b->language, ...$otherLanguages])),
            // the banner poster in the visitor's language (chosen by country, see App\Support\Posters)
            'posterUrl' => $posterUrl,
        ]);
    }

    public function detail(Book $b, ?bool $owned): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $this->title($b),
            'author' => $b->author,
            'authorId' => $b->author_id,
            'description' => $b->description ?? ($b->localized_descriptions[$b->language] ?? null)
                ?? ($b->localized_descriptions['fa'] ?? $b->localized_descriptions['en'] ?? null),
            'descriptions' => request()->is('v2/*') && ! empty($b->localized_descriptions)
                ? (object) $b->localized_descriptions : null,
            'requestableLanguages' => $this->requestableLanguages($b),
            'language' => $b->language,
            'pageCount' => $b->page_count,
            'coverUrl' => $this->coverUrl($b),
            ...$this->pricing($b),
            'hasPdf' => (bool) $b->has_pdf,
            'hasAudiobook' => $b->audiobookAvailable(),
            'audioTrackCount' => $b->audiobookAvailable() ? $b->audio_track_count : 0,
            'audioDurationMs' => $b->audiobookAvailable() ? $b->audio_total_duration_ms : 0,
            'contentVersion' => $b->content_version,
            'featured' => (bool) $b->featured,
            'categories' => $this->categories($b),
            'tags' => $b->tagNames(),
            'publishedAt' => Util::ms($b->published_at),
            'owned' => $owned,
            'rating' => ($b->rating_count ?? 0) > 0 ? round($b->rating_sum / $b->rating_count, 1) : null,
            'ratingCount' => (int) ($b->rating_count ?? 0),
        ]);
    }

    /** Shape of docs/api-contract.yaml#BookMeta, used by the library/social features. */
    public function meta(Book $b): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $this->title($b),
            'author' => $b->author,
            'pageCount' => $b->page_count,
            'coverUrl' => $this->coverUrl($b),
        ]);
    }

    /**
     * Who may read the book: everyone (FREE) or gold members (GOLD). Books are not sold; "price" stays at zero only
     * for app versions that still read it.
     */
    private function pricing(Book $b): array
    {
        return ['access' => $b->requiresPurchase() ? 'PAID' : ($b->isGold() ? 'GOLD' : 'FREE'),
            'price' => ['amount' => $b->requiresPurchase() ? $b->price_amount : 0, 'currency' => 'IRR']];
    }

    private function requestableLanguages(Book $book): array
    {
        if ($book->user_publisher_id !== null) {
            return [];
        }
        $languages = array_keys(\App\Support\Languages::NAMES);

        return $book->isEditionZeroCatalogBook() ? array_values(array_diff($languages, $book->sourceLanguageCodes())) : $languages;
    }

    public function categoryDto(Category $c): array
    {
        return ['slug' => $c->slug, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en];
    }

    private function title(Book $book): string|object
    {
        $titles = $book->localizedTitles();

        if (request()->is('v2/*')) return (object) $titles;
        $language = \App\Support\Region::current()['language'];
        return $titles[$language] ?? $titles['fa'] ?? $book->title;
    }

    private function coverUrl(Book $b): ?string
    {
        return $b->has_cover ? PublicUrls::cover($b->id, (int) $b->content_version) : null;
    }

    private function categories(Book $b): array
    {
        return $b->categories->sortBy([['sort_order', 'asc'], ['slug', 'asc']])
            ->map(fn (Category $c) => $this->categoryDto($c))->values()->all();
    }
}
