<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AutomaticCatalogCommandController
{
    public const SCOPE = 'store-listing';
    public const STAGES = ['TRANSLATE_TITLE', 'WRITE_STORE_DESCRIPTION', 'SET_CATEGORIES', 'BUILD_COVER', 'BUILD_POSTER'];

    public static function eligible(bool $publishing = false)
    {
        return DB::table('books')->where('origin', 'CATALOG')->whereNull('user_publisher_id')
            ->where('edition_number', 0)->where('gutenberg_id', '>', 0)->when(!$publishing, fn ($q) => $q->where('has_pdf', false))
            ->where('audio_track_count', 0)->whereIn('status', ['DRAFT','PUBLISHED']);
    }

    public static function needed(object $book, array $stages): array
    {
        $titles = json_decode($book->titles ?? '{}', true);
        $descriptions = json_decode($book->localized_descriptions ?? '{}', true);
        $missing = [
            'TRANSLATE_TITLE' => $book->language !== 'fa' && blank($titles['fa'] ?? null),
            'WRITE_STORE_DESCRIPTION' => blank($descriptions['fa'] ?? null) && ($book->language !== 'fa' || blank($book->description)),
            'SET_CATEGORIES' => !$book->categorized,
            'BUILD_COVER' => !$book->has_cover,
            'BUILD_POSTER' => !$book->poster,
        ];
        // A worker starts with an empty workspace. Local prerequisites are needed even when
        // the catalog already has the corresponding public image.
        if (in_array('PREPARE_PDF_COVER', $stages, true) || in_array('APPLY_COVER_TEMPLATE', $stages, true))
            $missing['BUILD_COVER'] = true;
        if (in_array('PUBLISH', $stages, true)) $missing['BUILD_POSTER'] = true;
        return array_values(array_filter($stages, fn ($stage) => $missing[$stage] ?? true));
    }

    public static function entry(array $config, string $id): array
    {
        foreach ($config['queue'] as $entry) if ($entry['id'] === $id) return $entry;
        abort(409, 'Book is outside the confirmed selection');
    }

    private static function persist(string $id, array $config): void
    {
        DB::table('studio_commands')->where('id', $id)->update([
            'configuration' => json_encode($config, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
    }

    private static function hasPersianEdition(string $id): bool
    {
        return DB::table('book_editions')->where('book_id', $id)->where('language', 'fa')->whereNotNull('storage_key')->exists();
    }

    public static function finish(string $commandId, string $id, bool $completed): void
    {
        $row = DB::table('studio_commands')->where('id', $commandId)->lockForUpdate()->first();
        $config = json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
        $entry = self::entry($config, $id);
        if (!$completed) {
            $config['failed'][] = $id;
            self::persist($commandId, $config);
            return;
        }
        $publish = in_array('PUBLISH', $entry['stages'], true);
        $book = self::eligible($publish)->where('id', $id)->where('status', $publish ? 'PUBLISHED' : $entry['status'])->lockForUpdate()->first();
        abort_unless($book, 409);
        $book->categorized = DB::table('book_categories')->where('book_id', $id)->exists();
        $book->poster = DB::table('book_posters')->where('book_id', $id)->where('language', 'fa')->exists();
        if ($publish) abort_unless($book->language === 'fa' ? $book->has_pdf : self::hasPersianEdition($id), 409);
        $outputs = array_values(array_intersect($entry['stages'], self::STAGES));
        if (in_array('APPLY_COVER_TEMPLATE', $entry['stages'], true)) $outputs[] = 'BUILD_COVER';
        abort_unless(self::needed($book, $outputs) === [], 409, 'Store details incomplete');
        $signed = [];
        foreach (json_decode($book->studio_process_signatures ?? '{}', true) as $receipt) {
            if (($receipt['algorithm'] ?? '') === 'varagh-store-'.$commandId && !empty($receipt['signature'])
                && ($receipt['language'] ?? null) === 'fa') $signed[] = $receipt['stage'];
        }
        abort_if(array_diff($entry['stages'], $signed) !== [], 409, 'Missing store receipts');
        if ($config['listInStore'] ?? true) {
            $changes = ['listed_on_demand' => !$publish, 'updated_at' => now()];
            if ($book->status === 'DRAFT') $changes += ['status' => 'PUBLISHED', 'published_at' => now()];
            DB::table('books')->where('id', $id)->update($changes);
        }
        $config['queue'] = array_values(array_filter($config['queue'], fn ($e) => $e['id'] !== $id));
        self::persist($commandId, $config);
    }
}

