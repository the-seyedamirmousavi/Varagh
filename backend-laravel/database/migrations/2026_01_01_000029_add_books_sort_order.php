<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Where the admin placed a book in the store by hand (lowest first). Books without a place come after the placed
 * ones, free before gold, newest first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('books', function (Blueprint $t) {
            $t->integer('sort_order')->nullable();
            $t->index('sort_order', 'ix_books_sort_order');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('books', 'sort_order')) {
            Schema::table('books', function (Blueprint $t) {
                $t->dropIndex('ix_books_sort_order');
                $t->dropColumn('sort_order');
            });
        }
    }
};
