<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banner posters of a book, one per language. Visitors see the one for their country's language (see
 * App\Support\Posters), so a book can be advertised with Persian, English and Russian artwork.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_posters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('book_id');
            $t->string('language', 8);
            $t->string('storage_key', 120);
            $t->string('content_type', 80);
            $t->bigInteger('size_bytes');
            $t->string('sha256', 64);
            $t->integer('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->unique(['book_id', 'language'], 'ux_book_posters_language');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_posters');
    }
};
