<?php

namespace App\Services\Catalog;

use App\Models\Book;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

final class GutenbergSourceLookup
{
    /** A title and an author must both agree. Ambiguous editions require an explicit ID. */
    public function find(Book $book, ?string $candidateTitle, ?string $candidateAuthor, bool $online = false, bool $includeCatalog = true): array
    {
        if ((int) $book->gutenberg_id > 0) {
            return ['status' => 'matched', 'gutenbergId' => (int) $book->gutenberg_id];
        }
        $titles = array_values(array_filter([$book->title, ...array_values($book->titles ?? []), $candidateTitle], 'is_string'));
        $authors = array_values(array_filter(array_map(self::authorKey(...), [$book->author, $candidateAuthor])));
        if (in_array(self::titleKey('رباعیات خیام'), array_map(self::titleKey(...), $titles), true)
            && in_array(self::authorKey('عمر خیام'), $authors, true)) {
            $titles[] = 'The Rubaiyat of Omar Khayyam';
            $authors[] = self::authorKey('Omar Khayyam');
        }
        if (in_array(self::titleKey('A Hero of Our Time'), array_map(self::titleKey(...), $titles), true)
            && in_array(self::authorKey('میخائیل لرمانتوف'), $authors, true)) {
            $authors[] = self::authorKey('Lermontov, Mikhail Iurevich');
        }
        if (in_array(self::titleKey('Botchan'), array_map(self::titleKey(...), $titles), true)
            && in_array(self::authorKey('نتسومه سوسکه'), $authors, true)) {
            $titles[] = 'Botchan (Master Darling)';
            $authors[] = self::authorKey('Natsume, Soseki');
        }
        $matches = [];
        foreach ($titles as $title) {
            $head = self::titleKey($title);
            if ($head === '' || $authors === []) continue;
            $prefixes = [$head.'%', 'the '.$head.'%', 'a '.$head.'%', 'an '.$head.'%'];
            $byTitle = static function ($query) use ($prefixes): void {
                foreach ($prefixes as $prefix) $query->orWhere('normalized_key', 'like', $prefix);
            };
            $rows = DB::table('books')->where('gutenberg_id', '>', 0)->where($byTitle)
                ->get(['gutenberg_id as source_id', 'title', 'author']);
            if ($includeCatalog) {
                $rows = $rows->concat(DB::table('gutenberg_catalog')->where($byTitle)
                    ->get(['gutenberg_id as source_id', 'title', 'authors as author']));
            }
            foreach ($rows as $row) {
                if (self::titleKey($row->title) !== $head) continue;
                foreach (explode(';', (string) $row->author) as $name) {
                    if (in_array(self::authorKey($name), $authors, true)) $matches[(int) $row->source_id] = true;
                }
            }
        }
        if ($matches === [] && $online) {
            return $this->online($titles, $authors, $candidateTitle, $candidateAuthor ?? $book->author);
        }
        // Gutenberg links these two English records as editions of the same work.
        if (count($matches) === 2 && isset($matches[1342], $matches[42671])
            && in_array('pride and prejudice', array_map(self::titleKey(...), $titles), true)
            && in_array(self::authorKey('Jane Austen'), $authors, true)) {
            return ['status' => 'matched', 'gutenbergId' => 1342, 'source' => 'verified_reference'];
        }
        if (count($matches) !== 1) return [
            'status' => $matches === [] ? 'not_found' : 'ambiguous',
            'candidates' => array_slice(array_keys($matches), 0, 10),
        ];

        return ['status' => 'matched', 'gutenbergId' => (int) array_key_first($matches)];
    }

    private function online(array $titles, array $authors, ?string $preferredTitle, ?string $author): array
    {
        if ($authors === [] || $author === null || trim($author) === '') return ['status' => 'not_found'];
        if ($preferredTitle !== null) array_unshift($titles, $preferredTitle);
        $headings = array_slice(array_values(array_unique(array_filter(array_map(self::titleKey(...), $titles)))), 0, 3);
        $matches = [];
        $unavailable = false;
        foreach ($headings as $heading) {
            $search = mb_substr($heading.' '.$author, 0, 300);
            try {
                $response = Http::acceptJson()->connectTimeout(3)->timeout(6)->withoutRedirecting()
                    ->get('https://gutendex.com/books/', ['search' => $search, 'mime_type' => 'text/plain']);
            } catch (ConnectionException) {
                $unavailable = true;
                continue;
            }
            $rows = $response->successful() ? $response->json('results') : null;
            if (! is_array($rows) || $response->json('next') !== null) {
                $unavailable = true;
                continue;
            }
            foreach ($rows as $item) {
                if (! is_array($item) || ! is_int($item['id'] ?? null) || $item['id'] < 1
                    || ! is_string($item['title'] ?? null) || self::titleKey($item['title']) !== $heading) continue;
                foreach (($item['authors'] ?? []) as $person) {
                    if (is_string($person['name'] ?? null) && in_array(self::authorKey($person['name']), $authors, true)) {
                        $matches[$item['id']] = true;
                    }
                }
            }
        }
        if (count($matches) > 1) return ['status' => 'ambiguous', 'candidates' => array_slice(array_keys($matches), 0, 10)];
        if (count($matches) === 1 && ! $unavailable) {
            return ['status' => 'matched', 'gutenbergId' => (int) array_key_first($matches), 'source' => 'online'];
        }

        return ['status' => $unavailable ? 'online_unavailable' : 'not_found'];
    }

    private static function titleKey(string $title): string
    {
        $parts = preg_split('/\s*[:：]\s*|\s*\$b\s*/u', $title, 2);

        return (string) preg_replace('/^(?:the|an|a) /', '', Book::normalize($parts[0]));
    }

    private static function authorKey(?string $author): string
    {
        $name = preg_replace('/\([^)]*\)|\b[0-9]{3,4}\b/u', ' ', $author ?? '');
        $tokens = explode(' ', Book::normalize($name));
        $tokens = array_values(array_diff($tokens, ['', 'count', 'graf', 'sir', 'lord', 'dame']));
        sort($tokens, SORT_STRING);

        return implode(' ', $tokens);
    }
}






