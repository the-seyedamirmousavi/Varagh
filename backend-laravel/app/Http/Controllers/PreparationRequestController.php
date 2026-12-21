<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\LibraryEntry;
use App\Models\User;
use App\Services\Catalog\CatalogService;
use App\Services\Catalog\PreparationAvailability;
use App\Services\Commerce\PremiumService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use App\Support\Languages;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class PreparationRequestController extends Controller
{
    public function __invoke(string $id, string $language, PremiumService $premium, PreparationAvailability $availability): JsonResponse
    {
        $language = Languages::normalize($language);
        abort_unless(isset(Languages::NAMES[$language]), 422);
        $user = CurrentUser::requireId();
        if (! $premium->isActive(null, $user)) {
            throw ApiException::forbidden('TRANSLATION_GOLD_REQUIRED', 'Translation is available to Gold members only');
        }

        return DB::transaction(function () use ($id, $language, $user, $availability) {
            $reader = User::whereKey($user)->lockForUpdate()->firstOrFail();
            $book = Book::whereKey($id)->where('origin', 'CATALOG')->whereNull('user_publisher_id')->lockForUpdate()->firstOrFail();
            abort_unless($book->status === 'PUBLISHED'
                || CatalogService::canPreviewBook($book, $user), 404);
            $active = array_column($availability->active($id, publicOnly: false), 'status', 'language');
            if (isset($active[$language])) {
                return response()->json(['language' => $language, 'status' => $active[$language]]);
            }
            $edition = max(1, (int) $book->edition_number);
            $ready = (($book->language === $language && $book->has_pdf)
                || DB::table('book_editions')->where('book_id', $id)->where('language', $language)->whereNotNull('storage_key')->exists());
            if ($ready) {
                return response()->json(['language' => $language, 'status' => 'READY']);
            }
            if ($book->isEditionZeroCatalogBook() && in_array($language, $book->sourceLanguageCodes(), true)) {
                throw ApiException::invalid('PREPARATION_UNAVAILABLE', 'Choose a language different from the source language');
            }
            if ($active !== []) {
                throw ApiException::conflict('BOOK_PREPARATION_ACTIVE', 'Another edition of this book is being prepared');
            }

            $now = now();
            $cutoff = $now->copy()->subRealHours(24);
            $last = $reader->last_translation_request_at;
            $recent = $last !== null ? \Illuminate\Support\Carbon::parse($last)->gt($cutoff)
                : DB::table('book_preparation_requests as r')
                    ->join('library_entries as e', 'e.id', '=', 'r.entry_id')
                    ->where('e.user_id', $user)->where('r.created_at', '>', $cutoff)->exists();
            if ($recent) {
                throw ApiException::tooMany('TRANSLATION_COOLDOWN', 'Only one translation request is allowed every 24 hours');
            }
            if ((int) $book->gutenberg_id <= 0) {
                throw ApiException::invalid('PREPARATION_UNAVAILABLE', 'No supported source for this book');
            }

            $entry = LibraryEntry::firstOrCreate(['user_id' => $user, 'book_id' => $id], ['status' => 'WANT_TO_READ']);
            $inserted = DB::table('book_preparation_requests')->insertOrIgnore(['entry_id' => $entry->id, 'language' => $language,
                'target_edition' => $edition, 'from_edition_zero' => $book->isEditionZeroCatalogBook(),
                'created_at' => $now, 'updated_at' => $now]);
            if ($inserted) {
                DB::table('users')->where('id', $user)->update(['last_translation_request_at' => $now]);
            }
            return response()->json(['language' => $language, 'status' => 'REQUESTED']);
        }, 3);
    }
}
