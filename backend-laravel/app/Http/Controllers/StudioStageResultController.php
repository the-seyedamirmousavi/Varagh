<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Panel\StudioCommandController;
use App\Models\Book;
use App\Support\Languages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class StudioStageResultController extends Controller
{
    public function index(string $id): JsonResponse
    {
        $book = Book::findOrFail($id);

        return response()->json(['signatures' => array_values($book->studio_process_signatures ?? [])])
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'lease' => ['required', 'uuid'],
            'edition' => ['required', 'integer', 'between:0,10000'],
            'stage' => ['required', Rule::in(array_keys(StudioCommandController::STAGES))],
            'language' => ['required', 'string', 'max:8'],
            'version' => ['required','integer','between:1,2147483647'],
            'algorithm' => ['required', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:200'],
            'provider' => ['sometimes', 'string', 'regex:/^[a-z0-9_-]{1,48}$/D'],
            'files' => ['present', 'array', 'max:25'],
            'files.*' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'metadata' => ['sometimes', 'array:titles,descriptions,categories'],
            'metadata.titles' => ['sometimes', 'array', 'max:20'],
            'metadata.titles.*' => ['required', 'string', 'max:300'],
            'metadata.descriptions' => ['sometimes', 'array', 'max:20'],
            'metadata.descriptions.*' => ['required', 'string', 'max:3000'],
            'metadata.categories' => ['sometimes', 'array', 'max:5'],
            'metadata.categories.*' => ['string', 'max:120', 'distinct', 'exists:categories,slug'],
        ]);
        $language = Languages::normalize($data['language']);
        abort_unless($language !== null, 422);
        abort_if(isset($data['metadata']) && ! in_array($data['stage'], ['TRANSLATE_TITLE', 'ENRICH_METADATA', 'WRITE_STORE_DESCRIPTION', 'SET_CATEGORIES'], true), 422);
        $token = $request->attributes->get('developer_token_id');
        abort_unless(is_string($token), 403);

        return DB::transaction(function () use ($data, $id, $token, $language) {
            // Queue claims lock the book before the work row, so stage results use the same order.
            $book = Book::whereKey($id)->lockForUpdate()->firstOrFail();
            $work = DB::table('studio_book_work')->where('book_id', $id)->lockForUpdate()->first();
            $owned = $work && $work->lease_id === $data['lease'] && $work->token_id === $token
                && (int) $work->target_edition === (int) $data['edition'] && $work->lease_until && now()->lt($work->lease_until);
            abort_unless($owned, 409);
            if ($work->auto_kind === 'reader' || $work->auto_kind === 'art') {
                abort_unless($language === ($work->preparation_language ?? 'fa')
                    && in_array($data['stage'], json_decode($work->required_stages, true), true)
                    && $data['algorithm'] === StudioCommandController::standardAlgorithm($data['stage'], (int)$data['version']), 422);
            }
            if ($work->auto_kind === 'reader' && $data['stage'] === 'BUILD_FINAL_BOOK') {
                abort_unless((int)$data['version'] >= 11 && isset($data['files']['book.pdf'], $data['files']['contents.json']),
                    422, 'Update Varagh Studio to build a verified linked contents page.');
                $required = json_decode($work->required_stages, true, flags: JSON_THROW_ON_ERROR);
                if (in_array('TRANSLATE', $required, true) && in_array('QUALITY_CONTROL', $required, true)) {
                    $reviewed = $data['files']['reviewed.txt'] ?? null;
                    $verified = false;
                    foreach ($book->studio_process_signatures ?? [] as $receipt) {
                        if (($receipt['stage'] ?? '') === 'QUALITY_CONTROL' && ($receipt['version'] ?? 0) >= 3
                            && ($receipt['lease'] ?? '') === $data['lease'] && ($receipt['language'] ?? '') === $language
                            && ($receipt['studio'] ?? '') === $token && ($receipt['edition'] ?? null) === (int)$data['edition']
                            && $reviewed && ($receipt['files']['reviewed.txt'] ?? null) === $reviewed && !empty($receipt['signature'])) {
                            $verified = true;
                            break;
                        }
                    }
                    abort_unless($verified, 409, 'Reviewed translation missing or changed.');
                }
            }
            $listing = false;
            if ($work->studio_command_id && (int) $data['edition'] === 0) {
                $command = json_decode(DB::table('studio_commands')->where('id', $work->studio_command_id)
                    ->value('configuration') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $listing = ($command['scope'] ?? null) === StudioCatalogCommandController::SCOPE;
                if ($listing) {
                    abort_if(!empty($command['textBatch']), 409, 'Use the text batch endpoint.');
                    $entry = StudioCatalogCommandController::entry($command, $id);
                    abort_unless($language === 'fa' && in_array($data['stage'], $entry['stages'], true)
                        && $data['algorithm'] === 'varagh-store-'.$work->studio_command_id, 422);
                }
            }
            // The reader plan omits translation for a matching source language.
            // Add an exemption for that stage, tied to the same source, lease and edition.
            if ($work->auto_kind === 'reader' && $language === 'fa'
                && in_array('fa', $book->source_languages ?? [], true)
                && $data['stage'] === 'DOWNLOAD_GUTENBERG' && isset($data['files']['source.txt'])
                && !in_array('TRANSLATE', json_decode($work->required_stages, true), true)) {
                $this->record($book, [
                    'lease' => $data['lease'], 'edition' => $data['edition'],
                    'stage' => 'TRANSLATE', 'version' => 5, 'model' => 'skipped-original-fa',
                    'algorithm' => StudioCommandController::standardAlgorithm('TRANSLATE', 5),
                    'files' => ['source.txt' => $data['files']['source.txt']],
                ], $token, 'fa', false);
            }
            return response()->json($this->record($book, $data, $token, $language, $listing));
        }, 3);
    }

    /** Caller holds the book and verified work lease locks. */
    public function record(Book $book, array $data, string $token, string $language, bool $listing): array
    {
        $id = $book->id;
        if ($data['stage'] === 'ENRICH_METADATA') {
            $metadata = $data['metadata'] ?? [];
            if ((int) $data['edition'] === 4) unset($metadata['descriptions']);
            $this->applyMetadata($book, $metadata, (int) $data['edition'] !== 4);
            DB::table('studio_book_work')->where('book_id', $id)->update(['metadata_completed_at' => now()]);
        }

        if ($data['stage'] === 'TRANSLATE_TITLE') {
            $title = trim(strip_tags($data['metadata']['titles']['fa'] ?? ''));
            abort_unless($language === 'fa' && ($book->language !== 'fa' || ($listing && $book->title === $title))
                && preg_match('/(?=\p{Arabic})\p{L}/u', $title) && ! preg_match('/\R/u', $title), 422);
            $titles = $book->localizedTitles();
            $model = $data['model'] ?? null;
            abort_unless(filled($model) && ($model !== 'existing-title' || filled($titles['fa'] ?? null)), 422);
            if (blank($titles['fa'] ?? null)) $titles['fa'] = $title;
            abort_unless($titles['fa'] === $title, 409, 'Persian title changed during translation.');
            $book->titles = $titles;
        }

        $description = null;
        if ($data['stage'] === 'WRITE_STORE_DESCRIPTION') {
            abort_unless($listing || (int) $data['edition'] === 4, 422);
            $this->applyMetadata($book, ['descriptions' => $data['metadata']['descriptions'] ?? []], false);
            $description = $book->localized_descriptions[$language] ?? null;
            abort_if(blank($description), 422, 'A store description in the requested language is required.');
        }

        $categories = [];
        if ($data['stage'] === 'SET_CATEGORIES') {
            abort_unless($listing || (int) $data['edition'] === 4, 422);
            $categoryIds = DB::table('categories')->whereIn('slug', $data['metadata']['categories'] ?? [])->pluck('id')->all();
            $book->categories()->syncWithoutDetaching($categoryIds);
            $categories = $book->categories()->orderBy('categories.slug')->pluck('categories.slug')->all();
            abort_if($categories === [], 422, 'At least one valid category is required for edition 4.');
        }

        ksort($data['files']);
        $receipt = ['bookId' => $id, 'lease' => $data['lease'], 'edition' => (int) $data['edition'],
            'stage' => $data['stage'], 'language' => $language, 'version' => (int)$data['version'], 'algorithm' => $data['algorithm'],
            'model' => $data['model'] ?? null, 'files' => $data['files'], 'studio' => $token];
        if (isset($data['provider'])) $receipt['provider'] = $data['provider'];
        if ($data['stage'] === 'TRANSLATE_AUTHOR') {
            $name = trim($data['metadata']['authors']['fa'] ?? '');
            abort_unless($listing && $language === 'fa' && filled($book->author) && mb_strlen($name) <= 200
                && preg_match('/(?=\p{Arabic})\p{L}/u',$name) && !preg_match('/[\p{N}a-z<>\r\n]/iu',$name)
                && ($data['files']['authors'] ?? '') === hash('sha256',$name),422);
            $receipt['sourceAuthorSha256'] = hash('sha256',$book->author);
            $receipt['authorName'] = $name;
        }
        if ($data['stage'] === 'SET_CATEGORIES') $receipt['categories'] = $categories;
        if ($data['stage'] === 'TRANSLATE_TITLE') {
            $receipt['sourceTitleSha256'] = hash('sha256', $book->title);
            $receipt['titleSha256'] = hash('sha256', $titles['fa']);
        }
        if ($description !== null) $receipt['descriptionSha256'] = hash('sha256', $description);
        $signature = hash_hmac('sha256', json_encode($receipt, JSON_THROW_ON_ERROR), (string) config('app.key'));
        $receipts = $book->studio_process_signatures ?? [];
        $receipts[$signature] ??= $receipt + ['signature' => $signature, 'recordedAt' => now()->toISOString()];
        $book->studio_process_signatures = $receipts;
        $book->save();

        return $receipts[$signature];
    }

    private function applyMetadata(Book $book, array $metadata, bool $assignCategories): void
    {
        $titles = $book->localizedTitles();
        $descriptions = $book->localized_descriptions ?? [];
        $primary = Languages::normalize($book->language) ?? 'fa';
        if (filled($book->description)) $descriptions[$primary] = $book->description;
        $allowed = array_values(array_unique([$primary, ...array_keys(Languages::NAMES),
            ...array_keys($titles), ...($book->source_languages ?? [])]));
        foreach (['titles' => &$titles, 'descriptions' => &$descriptions] as $key => &$values) {
            foreach ($metadata[$key] ?? [] as $code => $value) {
                $language = Languages::normalize($code);
                abort_unless($language !== null && in_array($language, $allowed, true), 422);
                $clean = trim(strip_tags($value));
                if (blank($values[$language] ?? null) && $clean !== '') $values[$language] = $clean;
            }
        }
        unset($values);
        $book->titles = $titles;
        $book->localized_descriptions = $descriptions;
        if (blank($book->description) && isset($descriptions[$primary])) $book->description = $descriptions[$primary];

        if ($assignCategories && !empty($metadata['categories']) && ! $book->categories()->exists()) {
            $ids = DB::table('categories')->whereIn('slug', $metadata['categories'])->pluck('id')->all();
            $book->categories()->syncWithoutDetaching($ids);
        }
    }
}
