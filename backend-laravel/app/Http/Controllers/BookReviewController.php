<?php

namespace App\Http\Controllers;

use App\Services\Catalog\BookReviewService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Readers' reviews of store books: everyone reads them, a reader with an account writes one (and only one) per book. */
class BookReviewController extends Controller
{
    public function __construct(private readonly BookReviewService $reviews)
    {
    }

    public function index(Request $request, string $id): JsonResponse
    {
        return response()->json($this->reviews->list($id, CurrentUser::id(), (int) $request->query('limit', 50)));
    }

    /** PUT {stars, body?}: the reader's review, new or replacing theirs. */
    public function save(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['stars' => ['required', 'integer'], 'body' => ['nullable', 'string', 'max:2000']]);

        return response()->json($this->reviews->save(CurrentUser::requireId(), $id, (int) $data['stars'], $data['body'] ?? null));
    }

    public function delete(string $id): JsonResponse
    {
        return response()->json($this->reviews->deleteMine(CurrentUser::requireId(), $id));
    }

    /** POST {reason}: SPAM, INAPPROPRIATE, SPOILER or OTHER. */
    public function report(Request $request, string $reviewId): Response
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:16']]);
        $this->reviews->report(CurrentUser::requireId(), $reviewId, $data['reason']);

        return response()->noContent();
    }
}
