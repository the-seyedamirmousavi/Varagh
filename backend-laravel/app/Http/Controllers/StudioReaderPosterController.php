<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Services\Admin\AdminMediaService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StudioReaderPosterController extends Controller
{
    public function index(): JsonResponse
    {
        $books = Book::where('origin', 'CATALOG')->where('status', 'PUBLISHED')->whereNotNull('user_publisher_id')
            ->where('price_amount', '>', 0)->where('has_cover', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('book_assets as a')->whereColumn('a.book_id', 'books.id')
                ->where('a.kind', 'COVER')->where('a.active', true)->whereIn('a.content_type', ['image/jpeg', 'image/png']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('book_posters as p')
                ->whereColumn('p.book_id', 'books.id')->whereColumn('p.language', 'books.language'))
            ->orderBy('published_at')->orderBy('id')->limit(3)->get(['id', 'title', 'author', 'language', 'content_version']);

        return response()->json(['books' => $books])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $id, AdminMediaService $media): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:300'],
            'file' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:5120'],
        ]);
        return DB::transaction(function () use ($request, $data, $id, $media) {
            $book = Book::whereKey($id)->whereNotNull('user_publisher_id')->where('origin', 'CATALOG')
                ->where('status', 'PUBLISHED')->where('price_amount', '>', 0)->lockForUpdate()->firstOrFail();
            if (DB::table('book_posters')->where('book_id', $id)->where('language', $book->language)->exists()) {
                return response()->json(['status' => 'EXISTS']);
            }
            abort_unless($book->content_version === (int) $data['version'] && $book->title === $data['title'], 409);
            $media->uploadPoster(CurrentUser::requireId(), $id, $book->language, $request->file('file'));

            return response()->json(['status' => 'PUBLISHED']);
        }, 3);
    }
}
