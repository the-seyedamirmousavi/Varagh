<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editions of a book in other languages. The book's own PDF (book_assets) stays its original edition in
 * books.language; each row here is one more language, with its own file and an optional translated title.
 * Owning the book gives every edition.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_editions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('book_id');
            $t->string('language', 8);
            $t->string('title', 300)->nullable();
            $t->string('storage_key', 120);
            $t->string('content_type', 80);
            $t->bigInteger('size_bytes');
            $t->string('sha256', 64);
            $t->integer('page_count')->nullable();
            $t->integer('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->unique(['book_id', 'language'], 'ux_book_editions_language');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_editions');
    }
};
