<?php

namespace App\Http\Controllers;

use App\Services\Media\AudioService;
use App\Services\Media\BookImagePreview;
use App\Services\Media\ContentService;
use App\Services\Media\RangeFileResponse;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reading and listening endpoints. Everything except covers needs an active entitlement for the book
 * (free books are open to anonymous readers while login is optional); the check happens on the server
 * for every single request. Supports HTTP Range and If-Range/ETag.
 */
class MediaController extends Controller
{
    public function __construct(
        private readonly ContentService $content,
        private readonly AudioService $audio,
        private readonly BookImagePreview $preview,
    ) {
    }

    /** Cover image of a store book (public). */
    public function cover(Request $request, string $id): BinaryFileResponse
    {
        $language = $request->query('language');
        $f = $this->content->cover($id, is_string($language) ? $language : null, CurrentUser::id());

        return $this->bookImage($request->boolean('preview') ? $this->preview->make($f, 480, 760) : $f);
    }

    /** A banner poster in one language. */
    public function poster(Request $request, string $id, string $language): BinaryFileResponse
    {
        $f = $this->content->poster($id, $language, viewer: CurrentUser::id());

        return $this->bookImage($request->boolean('preview') ? $this->preview->make($f, 960, 640) : $f);
    }

    private function bookImage(array $file): BinaryFileResponse
    {
        if ($file['private'] ?? false) {
            $response = RangeFileResponse::privateFile($file['path'], $file['contentType'], $file['sha256'], null);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return RangeFileResponse::publicImage($file['path'], $file['contentType'], $file['sha256']);
    }

    /** The book's PDF. ETag is the file's SHA-256; X-Content-Version matches contentVersion of the book. */
    public function pdf(Request $request, string $id): BinaryFileResponse|Response
    {
        $language = $request->query('language');
        $f = $this->content->pdf(CurrentUser::id(), $id, is_string($language) ? $language : null);
        if ($bad = RangeFileResponse::unsatisfiable($request, $f['path'])) {
            return $bad;
        }
        $suffix = is_string($language) ? preg_replace('/[^A-Za-z-]/', '', $language) : '';
        $response = RangeFileResponse::privateFile($f['path'], $f['contentType'], $f['sha256'], "book-{$id}".($suffix !== '' ? "-{$suffix}" : '').'.pdf');
        $response->headers->set('X-Content-Version', (string) $f['version']);

        return $response;
    }

    /** Audiobook manifest: tracks, chapters, stream URLs and the saved position. */
    public function manifest(string $id): JsonResponse
    {
        return response()->json($this->audio->manifest(CurrentUser::id(), $id));
    }

    /** Stream one audio track. Supports HTTP Range. */
    public function stream(Request $request, string $id, string $trackId): BinaryFileResponse|Response
    {
        $f = $this->audio->track(CurrentUser::id(), $id, $trackId);
        if ($bad = RangeFileResponse::unsatisfiable($request, $f['path'])) {
            return $bad;
        }

        return RangeFileResponse::privateFile($f['path'], $f['contentType'], $f['sha256'], null);
    }

    /** Saved listening position (204 if the reader never listened). */
    public function progress(string $id)
    {
        $progress = $this->audio->getProgress(CurrentUser::requireId(), $id);

        return $progress === null ? response()->noContent() : response()->json($progress);
    }

    /**
     * Save the listening position. The newest clientUpdatedAt wins; applied=false means the server already
     * had a newer position and returns it.
     */
    public function saveProgress(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'trackId' => ['required', 'uuid'],
            'positionMs' => ['required', 'integer', 'min:0'],
            'completed' => ['nullable', 'boolean'],
            'clientUpdatedAt' => ['nullable', 'integer'],
            'listenedMs' => ['nullable', 'integer', 'min:0'], // played since the last save, for the listening accounts
        ]);

        return response()->json($this->audio->saveProgress(CurrentUser::requireId(), $id, strtolower($data['trackId']),
            (int) $data['positionMs'], (bool) ($data['completed'] ?? false), isset($data['clientUpdatedAt']) ? (int) $data['clientUpdatedAt'] : null,
            (int) ($data['listenedMs'] ?? 0)));
    }

    /** The reader's listening history. */
    public function listening(Request $request): JsonResponse
    {
        return response()->json($this->audio->history(CurrentUser::requireId(), (int) $request->query('page', 0), (int) $request->query('size', 20)));
    }
}
