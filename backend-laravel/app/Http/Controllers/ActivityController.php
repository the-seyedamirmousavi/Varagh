<?php

namespace App\Http\Controllers;

use App\Services\Activity\LibraryService;
use App\Services\Activity\SocialService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use App\Support\Util;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Library sync, reading sessions, stats and social endpoints of docs/api-contract.yaml. */
class ActivityController extends Controller
{
    public function __construct(private readonly LibraryService $library, private readonly SocialService $social)
    {
    }

    /** All library entries of the signed-in user. */
    public function library(): JsonResponse
    {
        return response()->json($this->library->list(CurrentUser::requireId()));
    }

    /** Add a book to the library (idempotent). */
    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bookMeta' => ['required', 'array'],
            'bookMeta.title' => ['required', 'string', 'max:300'],
            'bookMeta.author' => ['nullable', 'string', 'max:200'],
            'bookMeta.pageCount' => ['nullable', 'integer', 'min:1'],
            'bookMeta.coverUrl' => ['nullable', 'string'],
            'status' => ['required', Rule::in(LibraryService::STATUSES)],
            'rating' => ['nullable', 'integer', 'min:0', 'max:5'],
        ]);

        return response()->json($this->library->add(CurrentUser::requireId(), $data['bookMeta'], $data['status'], $data['rating'] ?? null));
    }

    /** Update status, rating and/or progress; only sent fields change. */
    public function patch(Request $request, string $id): JsonResponse
    {
        return response()->json($this->library->patch(CurrentUser::requireId(), $id, $request->json()->all()));
    }

    public function remove(string $id): Response
    {
        $this->library->delete(CurrentUser::requireId(), $id);

        return response()->noContent();
    }

    /** Batch-upload reading sessions (idempotent on user, book, startedAt). */
    public function sessions(Request $request): Response
    {
        $payload = $request->json()->all();
        if (! array_is_list($payload)) {
            throw ApiException::badRequest('BAD_REQUEST', 'Malformed request');
        }
        validator(['sessions' => $payload], [
            'sessions' => ['array'],
            'sessions.*.bookId' => ['required', 'uuid'],
            'sessions.*.startedAt' => ['required', 'integer'],
            'sessions.*.endedAt' => ['required', 'integer'],
            'sessions.*.pagesRead' => ['required', 'integer', 'min:0'],
        ])->validate();
        $this->library->uploadSessions(CurrentUser::requireId(), array_map(fn ($s) => [
            'bookId' => strtolower($s['bookId']), 'startedAt' => (int) $s['startedAt'],
            'endedAt' => (int) $s['endedAt'], 'pagesRead' => (int) $s['pagesRead'],
        ], $payload));

        return response()->noContent();
    }

    /** Reading statistics from synced sessions and library. */
    public function stats(): JsonResponse
    {
        return response()->json($this->library->stats(CurrentUser::requireId()));
    }

    /** Public profile of a reader (404 if private). */
    public function reader(string $username): JsonResponse
    {
        return response()->json($this->social->reader(CurrentUser::requireId(), $username));
    }

    public function follow(string $id): Response
    {
        $this->social->follow(CurrentUser::requireId(), strtolower($id));

        return response()->noContent();
    }

    public function unfollow(string $id): Response
    {
        $this->social->unfollow(CurrentUser::requireId(), strtolower($id));

        return response()->noContent();
    }

    /** What followed readers started, are reading or finished (newest first). */
    public function feed(Request $request): JsonResponse
    {
        return response()->json($this->social->feed(CurrentUser::requireId(), $request->query('cursor')));
    }

    /** Public readers who have this book in their library. */
    public function readers(string $id): JsonResponse
    {
        return response()->json($this->social->readersOfBook(CurrentUser::requireId(), $id));
    }
}
