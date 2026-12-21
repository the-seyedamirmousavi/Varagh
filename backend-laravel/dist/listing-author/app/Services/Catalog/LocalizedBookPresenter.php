<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Support\Region;

final class LocalizedBookPresenter extends BookPresenter
{
    public static function persianAuthor(?string $original, array $receipts): ?string
    {
        $best = null;
        foreach ($receipts as $row) {
            if (($row['stage'] ?? '') !== 'TRANSLATE_AUTHOR' || ($row['language'] ?? '') !== 'fa'
                || empty($row['signature']) || empty($row['authorName'])
                || ($row['sourceAuthorSha256'] ?? '') !== hash('sha256',(string)$original)
                || ($row['files']['authors'] ?? '') !== hash('sha256',$row['authorName'])) continue;
            if (!$best || [$row['version'],$row['recordedAt']] > [$best['version'],$best['recordedAt']]) $best = $row;
        }
        return $best['authorName'] ?? null;
    }

    private function labels(Book $book, array $data, bool $detail = false): array
    {
        $lang = Region::current()['language'];
        $receipts = $book->studio_process_signatures;
        if (is_string($receipts)) $receipts = json_decode($receipts,true);
        $name = self::persianAuthor($book->author,$receipts ?? []);
        if ($name && $lang === 'fa') $data['author'] = $name;
        if ($name && request()->is('v2/*')) $data['authors'] = ['fa'=>$name] + [$book->language=>$book->author];
        if ($detail) {
            $texts = $book->localized_descriptions;
            if (is_string($texts)) $texts = json_decode($texts,true);
            if (filled($texts[$lang] ?? null)) $data['description'] = $texts[$lang];
            if ($texts && request()->is('v2/*')) $data['descriptions'] = (object)$texts;
        }
        return $data;
    }

    public function summary(Book $b, ?bool $owned, array $otherLanguages = [], ?string $posterUrl = null): array
    {
        return $this->labels($b,parent::summary($b,$owned,$otherLanguages,$posterUrl));
    }

    public function detail(Book $b, ?bool $owned): array
    {
        return $this->labels($b,parent::detail($b,$owned),true);
    }

    public function meta(Book $b): array
    {
        return $this->labels($b,parent::meta($b));
    }
}
