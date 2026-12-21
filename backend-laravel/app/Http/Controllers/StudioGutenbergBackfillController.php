<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Services\Catalog\GutenbergSourceLookup;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StudioGutenbergBackfillController
{
    private function missing()
    {
        return Book::query()->where('origin', 'CATALOG')->whereIn('status', ['DRAFT', 'PUBLISHED'])
            ->where(fn ($query) => $query->whereNull('gutenberg_id')->orWhere('gutenberg_id', 0));
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $after = $request->validate(['after' => ['nullable', 'uuid']])['after'] ?? null;
        $books = $this->missing()->when($after, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')->limit(100)->get(['id', 'title', 'titles', 'author']);

        return response()->json(['books' => $books])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $id, GutenbergSourceLookup $lookup): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $data = $request->validate([
            'title' => ['nullable', 'required_with:author', 'string', 'max:300'],
            'author' => ['nullable', 'required_with:title', 'string', 'max:200'],
            'online' => ['sometimes', 'boolean'],
        ]);
        $book = $this->missing()->whereKey($id)->first();
        if ($book === null) {
            $assigned = (int) Book::query()->where('origin', 'CATALOG')->whereKey($id)->value('gutenberg_id');
            return response()->json($assigned > 0
                ? ['status' => 'already_assigned', 'gutenbergId' => $assigned]
                : ['status' => 'not_eligible']);
        }
        $match = $lookup->find($book, $data['title'] ?? null, $data['author'] ?? null, $request->boolean('online'), includeCatalog: false);
        if ($match['status'] !== 'matched') return response()->json($match);
        $source = (int) $match['gutenbergId'];
        if ($source <= 0) return response()->json(['status' => 'not_found']);
        $existing = Book::query()->where('gutenberg_id', $source)->value('id');
        if ($existing !== null) {
            return response()->json($this->mergeImportedDraft($book, $existing, $source));
        }

        try {
            $saved = DB::table('books')->where('id', $id)->where('origin', 'CATALOG')->whereIn('status', ['DRAFT', 'PUBLISHED'])
                ->where(fn ($query) => $query->whereNull('gutenberg_id')->orWhere('gutenberg_id', 0))->where('title', $book->title)->where('author', $book->author)
                ->update(['gutenberg_id' => $source, 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate_id', 'gutenbergId' => $source]);
        }

        return response()->json(['status' => $saved ? 'saved' : 'book_changed', 'gutenbergId' => $source]);
    }
    private function mergeImportedDraft(Book $book, string $existingId, int $source): array
    {
        return DB::transaction(function () use ($book, $existingId, $source) {
            $locked = Book::query()->whereIn('id', [$book->id, $existingId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $keep = $locked->get($book->id);
            $draft = $locked->get($existingId);
            $conflict = ['status' => 'duplicate_requires_review', 'gutenbergId' => $source, 'existingBookId' => $existingId];
            if ($keep === null || (int) $keep->gutenberg_id > 0
                || $keep->title !== $book->title || $keep->author !== $book->author
                || $draft === null || (int) $draft->gutenberg_id !== $source
                || $draft->origin !== 'CATALOG' || $draft->status !== 'DRAFT' || (int) $draft->edition_number !== 0
                || $draft->has_pdf || $draft->has_cover || $draft->audiobook_enabled
                || ! empty($draft->studio_process_signatures)
                || \Illuminate\Support\Facades\Storage::disk('local')->allFiles("studio-files/$existingId") !== []) {
                return $conflict;
            }

            // Only discard an import stub with no media, reservations, or external references.
            $schema = DB::connection()->getSchemaBuilder();
            foreach ($schema->getTables() as $table) {
                $name = $table['name'];
                if (in_array($name, ['books', 'book_categories', 'book_tags'], true)) continue;
                $columns = array_filter($schema->getColumnListing($name), fn ($column) =>
                    $column === 'book_id' || str_ends_with($column, '_book_id'));
                foreach ($columns as $column) {
                    if (DB::table($name)->where($column, $existingId)->exists()) return $conflict;
                }
            }

            $keep->titles = array_replace($draft->localizedTitles(), $keep->localizedTitles());
            $keep->localized_descriptions = array_replace($draft->localized_descriptions ?? [], $keep->localized_descriptions ?? []);
            $keep->source_languages = array_values(array_unique(array_merge($keep->source_languages ?? [], $draft->source_languages ?? [])));
            if (blank($keep->description)) $keep->description = $draft->description;
            foreach (['book_categories' => 'category_id', 'book_tags' => 'tag'] as $table => $column) {
                $values = DB::table($table)->where('book_id', $existingId)->pluck($column);
                foreach ($values as $value) {
                    DB::table($table)->insertOrIgnore(['book_id' => $keep->id, $column => $value]);
                }
            }
            $draft->delete();
            $keep->gutenberg_id = $source;
            $keep->save();

            return ['status' => 'merged', 'gutenbergId' => $source, 'bookId' => $keep->id];
        }, 3);
    }

}
