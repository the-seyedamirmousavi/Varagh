<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use App\Support\Sql;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Shared catalog. origin = CATALOG rows are curated and sold; COMMUNITY rows are metadata created by
 * readers adding books to their library and are never sold or listed in the store.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('books', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('origin', 12);
            $t->string('title', 300);
            $t->string('author', 200)->nullable();
            $t->string('normalized_key', 520);
            $t->text('description')->nullable();
            $t->string('language', 8)->default('fa');
            $t->integer('page_count')->nullable();
            $t->string('status', 12);
            $t->bigInteger('price_amount')->default(0);
            $t->string('price_currency', 3)->default('IRR');
            $t->boolean('audiobook_enabled')->default(false);
            $t->integer('audio_track_count')->default(0);
            $t->bigInteger('audio_total_duration_ms')->default(0);
            $t->boolean('has_pdf')->default(false);
            $t->boolean('has_cover')->default(false);
            $t->integer('cover_version')->default(0);
            $t->integer('content_version')->default(0);
            $t->boolean('featured')->default(false);
            $t->dateTime('published_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->bigInteger('version')->default(0);
            $t->index(['origin', 'status', 'published_at'], 'ix_books_store');
            $t->index('normalized_key', 'ix_books_normalized_key');
        });
        DB::statement(Sql::mysql() ? 'create index ix_books_title_lower on books (title(191))' : 'create index ix_books_title_lower on books (lower(title))');

        Schema::create('categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('slug', 60)->unique();
            $t->string('name_fa', 80);
            $t->string('name_en', 80);
            $t->integer('sort_order')->default(0);
        });

        Schema::create('book_categories', function (Blueprint $t) {
            $t->uuid('book_id');
            $t->uuid('category_id');
            $t->primary(['book_id', 'category_id']);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->foreign('category_id')->references('id')->on('categories')->restrictOnDelete();
            $t->index('category_id', 'ix_book_categories_category');
        });

        Schema::create('book_tags', function (Blueprint $t) {
            $t->uuid('book_id');
            $t->string('tag', 40);
            $t->primary(['book_id', 'tag']);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
        });

        // Binary content lives in the storage backend; only opaque keys are stored here.
        Schema::create('book_assets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('book_id');
            $t->string('kind', 10);
            $t->string('storage_key', 120);
            $t->string('content_type', 80);
            $t->bigInteger('size_bytes');
            $t->string('sha256', 64);
            $t->integer('version');
            $t->boolean('active')->default(true);
            $t->dateTime('created_at', 6);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->index('book_id', 'ix_book_assets_book');
        });
        Sql::uniqueWhere('book_assets', 'ux_book_assets_active', ['book_id', 'kind'], 'active');

        Schema::create('audio_tracks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('book_id');
            $t->integer('position');
            $t->string('title', 200);
            $t->string('storage_key', 120);
            $t->string('content_type', 80);
            $t->bigInteger('size_bytes');
            $t->string('sha256', 64);
            $t->bigInteger('duration_ms');
            $t->dateTime('created_at', 6);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->index(['book_id', 'position'], 'ix_audio_tracks_book');
        });

        Schema::create('audio_chapters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('track_id');
            $t->integer('position');
            $t->string('title', 200);
            $t->bigInteger('start_ms');
            $t->foreign('track_id')->references('id')->on('audio_tracks')->cascadeOnDelete();
            $t->index(['track_id', 'position']);
        });
    }

    public function down(): void
    {
        foreach (['audio_chapters', 'audio_tracks', 'book_assets', 'book_tags', 'book_categories', 'categories', 'books'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
