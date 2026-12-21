<?php

namespace App\Services\Catalog;

use App\Models\Book;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class GutenbergManager
{
    /** @param resource $stream */
    public function import($stream, int $offset = 0, int $limit = PHP_INT_MAX): int
    {
        $columns = fgetcsv($stream, 0, ',', '"', '');
        if ($columns === false || ! empty(array_diff(['Text#', 'Title', 'Authors', 'Type'], $columns))) {
            throw new RuntimeException('Unexpected Gutenberg catalog header.');
        }

        if ($offset > 0 && fseek($stream, $offset) !== 0) {
            throw new RuntimeException('Invalid catalog offset.');
        }
        $batch = [];
        $count = 0;
        while ($limit-- > 0 && ($cells = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if ($cells === [null]) {
                continue;
            }
            if (count($cells) !== count($columns)) {
                throw new RuntimeException('Invalid Gutenberg catalog row.');
            }
            $row = array_combine($columns, $cells);
            $id = filter_var($row['Text#'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || $row['Type'] !== 'Text' || trim($row['Title']) === '') {
                continue;
            }

            $title = mb_substr($row['Title'], 0, 300, 'UTF-8');
            $author = mb_substr($row['Authors'], 0, 200, 'UTF-8');
            $languages = self::sourceLanguages($row['Language'] ?? '');
            $language = $languages[0] ?? 'und';
            $timestamp = now()->format('Y-m-d H:i:s.u');
            $batch[$id] = [
                'id' => (string) Str::uuid(),
                'origin' => 'CATALOG',
                'gutenberg_id' => $id,
                'title' => $title,
                'author' => $author,
                'normalized_key' => Book::normalize($title).'|'.Book::normalize($author),
                'language' => $language,
                'source_languages' => json_encode($languages, JSON_THROW_ON_ERROR),
                'titles' => self::encodeTitles($row['Title'], $language),
                'status' => 'PUBLISHED',
                'listed_on_demand' => true,
                'edition_number' => 0,
                'access' => 'GOLD',
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
            if (count($batch) === 200) {
                $count += $this->saveBatch($batch);
                $batch = [];
            }
        }

        return $count + $this->saveBatch($batch);
    }

    private static function sourceLanguages(string $field): array
    {
        $languages = array_map('trim', explode(';', $field));

        return array_values(array_unique(array_filter($languages, static fn (string $code): bool =>
            strlen($code) <= 8 && preg_match('/^[a-z]{2,3}(?:-[a-zA-Z0-9]+)*$/D', $code) === 1)));
    }

    public static function encodeTitles(string $title, string $language): string
    {
        $language = trim($language);
        $code = preg_match('/^[a-z]{2,3}(?:-[a-zA-Z0-9]+)*$/D', $language) ? $language : 'und';

        return json_encode([$code => $title], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function saveBatch(array $batch): int
    {
        if ($batch === []) {
            return 0;
        }
        $existing = Book::query()->where('origin', 'CATALOG')
            ->where(fn ($query) => $query->whereNull('gutenberg_id')->orWhere('edition_number', '>', 0))
            ->whereIn('normalized_key', array_column($batch, 'normalized_key'))
            ->pluck('normalized_key')->flip();
        foreach ($batch as $id => $row) {
            if ($existing->has($row['normalized_key'])) {
                unset($batch[$id]);

            }
        }
        $known = DB::table('books')->whereIn('gutenberg_id', array_keys($batch))
            ->get(['id', 'gutenberg_id', 'language', 'source_languages', 'titles'])
            ->keyBy('gutenberg_id');
        foreach ($known as $id => $book) {
            $row = $batch[$id];
            if ($book->source_languages !== null || $row['source_languages'] === '[]') {
                continue;
            }

            $update = ['source_languages' => $row['source_languages'], 'updated_at' => $row['updated_at']];
            $titles = json_decode($book->titles ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $draft = DB::table('books')->where('id', $book->id)->where('origin', 'CATALOG')
                ->where('status', 'DRAFT')->where('edition_number', 0)->whereNull('source_languages')
                ->where('language', $book->language)->where('titles', $book->titles);
            if ($book->language === 'und') {
                $update['language'] = $row['language'];
                $titles[$row['language']] ??= $titles['und'] ?? $row['title'];
                unset($titles['und']);
                $update['titles'] = json_encode($titles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $draft->update($update);
        }
        $new = array_diff_key($batch, $known->all());
        if ($new === []) {
            return 0;
        }
        foreach ($new as &$row) $row['author_id'] = \App\Models\Author::idFor($row['author']);
        unset($row);
        DB::table('books')->upsert(array_values($new), ['gutenberg_id'],
            ['gutenberg_id']);

        return DB::table('books')->whereIn('id', array_column($new, 'id'))->count();
    }
}
