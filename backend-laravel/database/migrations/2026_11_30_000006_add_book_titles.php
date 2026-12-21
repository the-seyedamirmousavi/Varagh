<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->json('titles')->nullable());
        Schema::table('gutenberg_catalog', fn (Blueprint $table) => $table->json('titles')->nullable());
        DB::table('gutenberg_catalog')->chunkById(200, function ($records) {
            foreach ($records as $record) {
                $metadata = json_decode($record->metadata, true, flags: JSON_THROW_ON_ERROR);
                DB::table('gutenberg_catalog')->where('gutenberg_id', $record->gutenberg_id)
                    ->update(['titles' => \App\Services\Catalog\GutenbergManager::encodeTitles($record->title, $metadata['Language'] ?? '')]);
            }
        }, 'gutenberg_id');

        DB::table('books')->select('id', 'language', 'title')->chunkById(200, function ($books) {
            $editions = DB::table('book_editions')->whereIn('book_id', $books->pluck('id'))
                ->whereNotNull('title')->get()->groupBy('book_id');
            foreach ($books as $book) {
                $titles = [];
                foreach ($editions->get($book->id, []) as $edition) {
                    if (trim($edition->title) !== '') {
                        $titles[$edition->language] = $edition->title;
                    }
                }
                $titles[$book->language ?: 'fa'] = $book->title;
                DB::table('books')->where('id', $book->id)
                    ->update(['titles' => json_encode($titles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('gutenberg_catalog', fn (Blueprint $table) => $table->dropColumn('titles'));
        Schema::table('books', fn (Blueprint $table) => $table->dropColumn('titles'));
    }
};