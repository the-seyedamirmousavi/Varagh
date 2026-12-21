<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What readers think of a store book: one review per reader (stars and, if they like, a few words), kept on the book
 * as a running count and sum so lists can show the average without counting. Reports of a review are kept apart from
 * the voices' reports; enough of them hide the review until an admin decides.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_reviews', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('book_id');
            $t->uuid('user_id');
            $t->unsignedTinyInteger('stars'); // 1..5
            $t->text('body')->nullable();
            $t->boolean('hidden')->default(false);
            $t->integer('open_reports')->default(0);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['book_id', 'user_id'], 'ux_book_review');
            $t->index(['book_id', 'created_at'], 'ix_book_reviews_book');
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('book_review_reports', function (Blueprint $t) {
            $t->uuid('review_id');
            $t->uuid('reporter_id');
            $t->string('reason', 16);
            $t->dateTime('created_at', 6);
            $t->primary(['review_id', 'reporter_id']);
            $t->foreign('review_id')->references('id')->on('book_reviews')->cascadeOnDelete();
        });

        Schema::table('books', function (Blueprint $t) {
            if (! Schema::hasColumn('books', 'rating_count')) {
                $t->integer('rating_count')->default(0);
            }
            if (! Schema::hasColumn('books', 'rating_sum')) {
                $t->integer('rating_sum')->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_review_reports');
        Schema::dropIfExists('book_reviews');
        Schema::table('books', function (Blueprint $t) {
            foreach (['rating_count', 'rating_sum'] as $c) {
                if (Schema::hasColumn('books', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
