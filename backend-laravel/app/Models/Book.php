<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Book extends BaseModel
{
    protected $casts = [
        'page_count' => 'integer', 'price_amount' => 'integer', 'audiobook_enabled' => 'boolean',
        'audio_track_count' => 'integer', 'audio_total_duration_ms' => 'integer', 'has_pdf' => 'boolean',
        'has_cover' => 'boolean', 'cover_version' => 'integer', 'content_version' => 'integer', 'featured' => 'boolean',
        'published_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'version' => 'integer',
    ];

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'book_categories', 'book_id', 'category_id');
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
}
