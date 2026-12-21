<?php

namespace App\Http\Controllers;

use App\Services\Media\RangeFileResponse;
use App\Services\Voices\ExploreService;
use App\Services\Voices\VoiceCommunityService;
use App\Services\Voices\VoiceService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** «صداها»: recording studio (the creator), listening, reviews, reports and the explore page. */
class VoiceController extends Controller
{
    public function __construct(
        private readonly VoiceService $voices,
        private readonly VoiceCommunityService $community,
        private readonly ExploreService $explore,
    ) {
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------------------- browse

    public function categories(): JsonResponse
    {
        return $this->json($this->voices->categories());
    }

    public function explore(): JsonResponse
    {
        return $this->json($this->explore->explore(CurrentUser::id()));
    }

    public function category(string $slug): JsonResponse
    {
        return $this->json($this->explore->category($slug, CurrentUser::id()));
    }

    public function search(Request $request): JsonResponse
    {
        return $this->json($this->explore->search((string) $request->query('q', '')));
    }

    public function creator(string $username): JsonResponse
    {
        return $this->json($this->explore->creator($username, CurrentUser::id()));
    }

    public function show(string $id): JsonResponse
    {
        return $this->json($this->voices->detail($id, CurrentUser::id()));
    }

    public function cover(string $id): BinaryFileResponse
    {
        $f = $this->voices->coverFile($id);

        return RangeFileResponse::publicImage($f['path'], $f['contentType'], $f['sha256']);
    }

    public function stream(Request $request, string $id, string $chapterId): BinaryFileResponse|Response
    {
        $f = $this->voices->chapterFile($id, $chapterId, CurrentUser::id());
        if ($bad = RangeFileResponse::unsatisfiable($request, $f['path'])) {
            return $bad;
        }

        return RangeFileResponse::privateFile($f['path'], $f['contentType'], $f['sha256'], null);
    }

    public function comments(Request $request, string $id): JsonResponse
    {
        return $this->json($this->community->comments($id, CurrentUser::id(), (int) $request->query('limit', 50)));
    }

    // ---------------------------------------------------------------- the creator

    public function mine(): JsonResponse
    {
        return $this->json($this->voices->mine(CurrentUser::requireId()));
    }

    public function create(Request $request): JsonResponse
    {
        $work = $this->voices->create(CurrentUser::requireId(), $request->only(['title', 'description', 'category', 'language', 'access', 'rights', 'rightsNote']));

        return $this->json($this->voices->detail($work->id, CurrentUser::requireId()), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->voices->update(CurrentUser::requireId(), $id, $request->only(['title', 'description', 'category', 'language', 'access', 'rights', 'rightsNote']));

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function uploadCover(Request $request, string $id): JsonResponse
    {
        $this->voices->uploadCover(CurrentUser::requireId(), $id, $request->file('file'));

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    /** Multipart: file (the recording), title, durationMs, position (optional, 1-based). */
    public function addChapter(Request $request, string $id): JsonResponse
    {
        if ($request->file('file')?->getError() === UPLOAD_ERR_PARTIAL) {
            throw ApiException::invalid('UPLOAD_INCOMPLETE', 'The audio upload was interrupted. Please retry.');
        }

        $request->validate(['title' => ['required', 'string', 'max:120'], 'durationMs' => ['required', 'integer', 'min:1'], 'position' => ['nullable', 'integer', 'min:1']]);
        $this->voices->addChapter(CurrentUser::requireId(), $id, $request->file('file'), (string) $request->input('title'),
            (int) $request->input('durationMs'), $request->filled('position') ? (int) $request->input('position') : null);

        return $this->json($this->voices->detail($id, CurrentUser::requireId()), 201);
    }

    public function renameChapter(Request $request, string $id, string $chapterId): JsonResponse
    {
        $request->validate(['title' => ['required', 'string', 'max:120']]);
        $this->voices->renameChapter(CurrentUser::requireId(), $id, $chapterId, (string) $request->input('title'));

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function reorder(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['chapterIds' => ['required', 'array'], 'chapterIds.*' => ['string']]);
        $this->voices->reorderChapters(CurrentUser::requireId(), $id, $data['chapterIds']);

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function reorderMine(Request $request): JsonResponse
    {
        $data = $request->validate(['workIds' => ['required', 'array', 'max:500'], 'workIds.*' => ['string']]);
        $this->voices->reorderWorks(CurrentUser::requireId(), $data['workIds']);

        return $this->json($this->voices->mine(CurrentUser::requireId()));
    }

    public function deleteChapter(string $id, string $chapterId): JsonResponse
    {
        $this->voices->deleteChapter(CurrentUser::requireId(), $id, $chapterId);

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $this->voices->publish(CurrentUser::requireId(), $id);

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function unpublish(string $id): JsonResponse
    {
        $this->voices->unpublish(CurrentUser::requireId(), $id);

        return $this->json($this->voices->detail($id, CurrentUser::requireId()));
    }

    public function delete(string $id): Response
    {
        $this->voices->delete(CurrentUser::requireId(), $id);

        return response()->noContent();
    }

    // ---------------------------------------------------------------- the listener


    /** {chapterId, positionMs, listenedMs, completed} */
    public function listen(Request $request, string $id): Response
    {
        $data = $request->validate(['chapterId' => ['nullable', 'string'], 'positionMs' => ['required', 'integer', 'min:0'],
            'listenedMs' => ['required', 'integer', 'min:0'], 'completed' => ['nullable', 'boolean']]);
        $this->voices->recordListening(CurrentUser::requireId(), $id, $data['chapterId'] ?? null, (int) $data['positionMs'], (int) $data['listenedMs'], (bool) ($data['completed'] ?? false));

        return response()->noContent();
    }

    /** {body, stars?, parentId?} */
    public function comment(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:1000'], 'stars' => ['nullable', 'integer'], 'parentId' => ['nullable', 'string']]);

        return $this->json($this->community->comment(CurrentUser::requireId(), $id, $data['body'], isset($data['stars']) ? (int) $data['stars'] : null, $data['parentId'] ?? null), 201);
    }

    public function deleteComment(string $id, string $commentId): Response
    {
        $this->community->deleteComment(CurrentUser::requireId(), $commentId);

        return response()->noContent();
    }


    public function like(string $id): JsonResponse
    {
        return response()->json(app(\App\Services\Voices\CreatorActivityService::class)->like(CurrentUser::requireId(), $id));
    }

    public function unlike(string $id): JsonResponse
    {
        return response()->json(app(\App\Services\Voices\CreatorActivityService::class)->unlike(CurrentUser::requireId(), $id));
    }

    /** What happened to the reader's recordings and comments: likes, reviews, comments, replies, milestones. */
    public function activity(Request $request): JsonResponse
    {
        return response()->json(app(\App\Services\Voices\CreatorActivityService::class)->activity(CurrentUser::requireId(), (int) $request->query('limit', 50)));
    }

    public function activityRead(Request $request): Response
    {
        app(\App\Services\Voices\CreatorActivityService::class)->markRead(CurrentUser::requireId(), $request->validate(['id' => ['sometimes', 'integer', 'min:1']])['id'] ?? null);

        return response()->noContent();
    }

    /** How the reader's recordings are doing: totals, this week against last week, the best of the week. */
    public function creatorStats(): JsonResponse
    {
        return response()->json(app(\App\Services\Voices\CreatorActivityService::class)->stats(CurrentUser::requireId()));
    }

    /** POST /v1/reports {targetType: WORK|COMMENT, targetId, reason, details?} */
    public function report(Request $request): Response
    {
        $data = $request->validate(['targetType' => ['required', 'string'], 'targetId' => ['required', 'string'], 'reason' => ['required', 'string'], 'details' => ['nullable', 'string', 'max:500']]);
        $this->community->report(CurrentUser::requireId(), $data['targetType'], $data['targetId'], $data['reason'], $data['details'] ?? null);

        return response()->noContent();
    }
}
