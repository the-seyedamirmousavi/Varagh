<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudioGutenbergCategoriesController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shelves' => ['required', 'array', 'max:500'],
            'shelves.*' => ['required', 'array:slug,fa,en'],
            'shelves.*.slug' => ['required', 'distinct', 'regex:/^pg-[a-z0-9-]{1,57}$/D'],
            'shelves.*.fa' => ['required', 'string', 'max:80'],
            'shelves.*.en' => ['required', 'string', 'max:80'],
            'updateLabels' => ['sometimes', 'boolean'],
            'books' => ['present', 'array', 'max:1500'],
            'books.*' => ['required', 'array:id,shelves'],
            'books.*.id' => ['required', 'distinct', 'integer', 'min:1'],
            'books.*.shelves' => ['required', 'array', 'max:50'],
            'books.*.shelves.*' => ['required', 'integer', 'min:0'],
        ]);

        return response()->json(DB::transaction(function () use ($data) {
            $shelves = array_values($data['shelves']);
            foreach ($shelves as $shelf) {
                DB::table('categories')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'slug' => $shelf['slug'], 'name_fa' => $shelf['fa'], 'name_en' => $shelf['en'],
                ]);
            }
            if ($data['updateLabels'] ?? false) {
                foreach ($shelves as $shelf) {
                    DB::table('categories')->where('slug', $shelf['slug'])->update(['name_fa' => $shelf['fa']]);
                }
            }
            $categoryIds = DB::table('categories')->whereIn('slug', array_column($shelves, 'slug'))->pluck('id', 'slug');
            $bookIds = DB::table('books')->where('origin', 'CATALOG')
                ->whereIn('gutenberg_id', array_column($data['books'], 'id'))->pluck('id', 'gutenberg_id');
            $links = [];
            foreach ($data['books'] as $book) {
                $id = $bookIds[$book['id']] ?? null;
                if ($id === null) continue;
                foreach (array_unique($book['shelves']) as $index) {
                    $slug = $shelves[$index]['slug'] ?? null;
                    abort_if($slug === null, 422, 'Invalid shelf index.');
                    $links[] = ['book_id' => $id, 'category_id' => $categoryIds[$slug]];
                }
            }
            $added = 0;
            foreach (array_chunk($links, 350) as $chunk) {
                $added += DB::table('book_categories')->insertOrIgnore($chunk);
            }

            return ['categories' => count($categoryIds), 'books' => count($bookIds), 'newAssignments' => $added];
        }, 3));
    }
}
