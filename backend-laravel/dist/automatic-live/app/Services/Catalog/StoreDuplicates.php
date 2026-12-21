<?php

namespace App\Services\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class StoreDuplicates
{
    public static function hidden(): array
    {
        $catalog = DB::table('books')->where('origin', 'CATALOG')->where('status', 'PUBLISHED')
            ->whereNull('user_publisher_id')->where('price_amount', 0);
        $state = (clone $catalog)->selectRaw('count(*) as n, max(updated_at) as stamp')->first();
        return Cache::remember("store:duplicates:v2:$state->n:$state->stamp", 120, function () use ($catalog) {
            $rows = $catalog->select(['id','title','titles','author','studio_process_signatures',
                'edition_number','has_pdf','audio_track_count','access','gutenberg_id'])
                ->orderByDesc('has_pdf')->orderByDesc('audio_track_count')->orderByDesc('edition_number')
                ->orderByRaw("case when access='FREE' then 0 else 1 end")
                ->orderByDesc('has_cover')->orderBy('published_at')->orderBy('id')->lazy(250);
            return self::find($rows);
        });
    }

    // Input is ranked best first. Never remove an available download or recording.
    public static function find(iterable $rows): array
    {
        $seen = $hidden = [];
        foreach ($rows as $book) {
            $keys = self::keys($book);
            $raw = !$book->has_pdf && !$book->audio_track_count && !$book->edition_number
                && $book->gutenberg_id > 0 && $book->access === 'GOLD';
            if ($raw && array_intersect_key($keys, $seen)) {
                $hidden[] = $book->id;
                continue;
            }
            $seen += $keys;
        }
        return $hidden;
    }

    private static function keys(object $book): array
    {
        $titles = (array) json_decode($book->titles ?? '', true);
        $titles[] = $book->title;
        $receipts = (array) json_decode($book->studio_process_signatures ?? '', true);
        $part = '';
        foreach ($titles as $label) {
            if (is_string($label) && preg_match('/\b(?:vol(?:ume)?|part|book|جلد|بخش)\.?\s+([0-9۰-۹]+|[ivxlcdm]+|اول|دوم|سوم)\b/iu', $label, $match)) {
                $part = mb_strtolower($match[1]);
                break;
            }
        }
        $names = [$book->author, LocalizedBookPresenter::persianAuthor($book->author, $receipts)];
        $keys = [];
        foreach (array_filter($names) as $name) {
            $name = preg_replace('/,?\s*\d{3,4}\s*[-–]\s*\d{0,4}$/u', '', trim($name));
            if (str_contains($name, '،')) $name = explode('،', $name)[0];
            if (substr_count($name, ',') === 1) $name = implode(' ', array_reverse(explode(',', $name)));
            $author = match (self::normalize($name)) {
                'marktwain','مارکتواین','مارکتوین' => 'marktwain',
                'hgwells','herbertgeorgewells','هربرتجورجولز','اچجیولز' => 'hgwells',
                default => self::normalize($name),
            };
            if (in_array($author, ['', 'unknown','anonymous','various','ناشناس','نویسندهناشناس'],true)) continue;
            foreach ($titles as $title) {
                if (!is_string($title)) continue;
                $title = preg_split('/\s*[;؛,،:]\s*(?:یا|or)\s+/iu', $title, 2)[0];
                $title = self::normalize($title);
                if (mb_strlen($title) >= 4) $keys[hash('sha256', $author.'|'.$title.'|'.$part)] = true;
            }
        }
        return $keys;
    }

    private static function normalize(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', strtr(mb_strtolower($text), ['ي'=>'ی','ك'=>'ک','ۀ'=>'ه']));
    }
}
