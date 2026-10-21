<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Models\Category;
use App\Services\Commerce\DiscountService;
use App\Support\PublicUrls;
use App\Support\Util;

/** Entity to API-shape mapping. Categories must be loaded (or are loaded lazily). */
class BookPresenter
{
    public function __construct(private readonly DiscountService $discounts)
    {
    }

    public function summary(Book $b, ?bool $owned): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $b->title,
            'author' => $b->author,
            'coverUrl' => $this->coverUrl($b),
            ...$this->pricing($b),
            'hasPdf' => (bool) $b->has_pdf,
            'hasAudiobook' => $b->audiobookAvailable(),
            'audioDurationMs' => $b->audiobookAvailable() ? $b->audio_total_duration_ms : 0,
            'featured' => (bool) $b->featured,
            'categories' => $this->categories($b),
            'publishedAt' => Util::ms($b->published_at),
            'owned' => $owned,
        ]);
    }

    public function detail(Book $b, ?bool $owned): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $b->title,
            'author' => $b->author,
            'description' => $b->description,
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
        ]);
    }

    /** Shape of docs/api-contract.yaml#BookMeta, used by the library/social features. */
    public function meta(Book $b): array
    {
        return Util::compact([
            'id' => $b->id,
            'title' => $b->title,
            'author' => $b->author,
            'pageCount' => $b->page_count,
            'coverUrl' => $this->coverUrl($b),
        ]);
    }

    /**
     * "price" is what this reader pays now. With a discount, "originalPrice" is the catalog price and "discount"
     * says which one and until when (endsAt is absent when the discount has no end).
     */
    private function pricing(Book $b): array
    {
        $deal = $this->discounts->forViewer($b);
        if ($deal === null) {
            return ['price' => $this->price($b)];
        }
        $d = $deal['discount'];

        return [
            'price' => ['amount' => $deal['final'], 'currency' => $b->price_currency],
            'originalPrice' => $this->price($b),
            'discount' => Util::compact(['id' => $d->id, 'name' => $d->name, 'occasion' => $d->occasion, 'percent' => $deal['percent'], 'endsAt' => Util::ms($d->ends_at)]),
        ];
    }

    public function price(Book $b): array
    {
        return ['amount' => (int) $b->price_amount, 'currency' => $b->price_currency];
    }

    public function categoryDto(Category $c): array
    {
        return ['slug' => $c->slug, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en];
    }

    private function coverUrl(Book $b): ?string
    {
        return $b->has_cover ? PublicUrls::cover($b->id, (int) $b->cover_version) : null;
    }

    private function categories(Book $b): array
    {
        return $b->categories->sortBy([['sort_order', 'asc'], ['slug', 'asc']])
            ->map(fn (Category $c) => $this->categoryDto($c))->values()->all();
    }
}
