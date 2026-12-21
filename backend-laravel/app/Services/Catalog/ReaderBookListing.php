<?php

namespace App\Services\Catalog;

use App\Models\Book;
use App\Models\Category;
use Illuminate\Support\Facades\DB;

final class ReaderBookListing
{
    public const RULES = [
        'title' => ['required', 'string', 'max:300'],
        'description' => ['required', 'string', 'max:5000'],
        'priceToman' => ['required', 'integer', 'min:1000', 'max:10000000'],
        'genre' => ['required', 'string', 'exists:categories,slug'],
    ];

    public function update(string $userId, string $bookId, array $data): void
    {
        DB::transaction(function () use ($userId, $bookId, $data) {
            $book = Book::whereKey($bookId)->where('user_publisher_id', $userId)->where('origin', 'CATALOG')
                ->where('status', 'PUBLISHED')->lockForUpdate()->firstOrFail();
            $book->fill(['title' => $data['title'], 'description' => $data['description'], 'price_amount' => 10 * $data['priceToman'], 'price_currency' => 'IRR']);
            $book->refreshNormalizedKey();
            $book->save();
            $book->categories()->sync([Category::where('slug', $data['genre'])->firstOrFail()->id]);
            app(\App\Services\Commerce\EntitlementService::class)->grant($userId, $book->id, null, 'AUTHOR');
        });
    }
}
