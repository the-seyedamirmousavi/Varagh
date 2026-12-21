<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Catalog\BookReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** «نظر کتاب‌ها»: readers' reviews of store books, reported ones first; show, hide or delete. */
class ReviewPanelController extends Controller
{
    public function __construct(private readonly BookReviewService $reviews)
    {
    }

    public function index(Request $request): View
    {
        $book = $request->query('book');
        $book = is_string($book) && \Illuminate\Support\Str::isUuid($book) ? strtolower($book) : null;

        return view('panel.reviews', [
            'items' => $this->reviews->forPanel($book, 200),
            'book' => $book,
            'bookTitle' => $book === null ? null : \App\Models\Book::whereKey($book)->value('title'),
        ]);
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['SHOW', 'HIDE', 'DELETE'])]]);
        $this->reviews->decide($id, $data['action']);

        return back()->with('ok', ['SHOW' => 'نظر نمایش داده می‌شود.', 'HIDE' => 'نظر پنهان شد.', 'DELETE' => 'نظر حذف شد.'][$data['action']]);
    }
}
