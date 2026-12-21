<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\StudioToken;
use App\Services\Admin\AdminBookService;
use App\Services\Admin\AdminMediaService;
use App\Services\AuditService;
use App\Support\PublicUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * VaraghStudio, the desktop program that publishes books, under /v1/studio with a studio token (StudioTokenAuth).
 * Every step goes through the same services as the admin panel's buttons, so the rules stay the same: a draft is
 * made like «کتاب تازه», files are checked like the panel's uploads, and publishing still needs a PDF or an audiobook.
 * Each action is recorded in the audit log under the token's owner, with the token's name.
 */
class StudioController extends Controller
{
    public function __construct(
        private readonly AdminBookService $books,
        private readonly AdminMediaService $media,
        private readonly AuditService $audit,
    ) {
    }

    /** A draft from JSON; answers 201 with the book's state and id. */
    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:300'],
            'author' => ['nullable', 'string', 'max:200'],
            'translator' => ['nullable', 'string', 'max:200'],
            'source' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:20000'],
            'lang' => ['nullable', 'string', 'regex:/^[a-z]{2,3}$/'],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2,3}$/'],
            'pageCount' => ['nullable', 'integer', 'min:1'],
            'access' => ['nullable', 'string', Rule::in(['FREE', 'GOLD', 'free', 'gold'])],
            'category' => ['nullable', 'string', 'max:60', Rule::exists('categories', 'slug')],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'min:1', 'max:60', Rule::exists('categories', 'slug')],
            'tags' => ['nullable', 'array', 'max:30'],
            'tags.*' => ['string', 'min:1', 'max:40'],
        ], ['category.exists' => 'Unknown category slug', 'categories.*.exists' => 'Unknown category slug']);
        $categories = array_values(array_unique(array_filter([...($data['categories'] ?? []), $data['category'] ?? null])));
        $owner = $this->owner($request);
        $book = $this->books->create($owner, [
            'title' => (string) $data['title'], 'author' => $data['author'] ?? null, 'description' => $data['description'] ?? null,
            'language' => $data['lang'] ?? $data['language'] ?? null, 'pageCount' => $data['pageCount'] ?? null,
            'access' => strtoupper((string) ($data['access'] ?? 'FREE')), 'categories' => $categories, 'tags' => $data['tags'] ?? [],
        ]);
        $this->media->ensureCover($owner, $book['id']); // a generated cover until a real one is uploaded, as in the panel
        // The store has no fields for the translator or the source; they are kept in the log so nothing is lost silently.
        $this->log($request, 'BOOK_CREATED', $book['id'], 'title='.$book['title']
            .(isset($data['translator']) ? ' translator='.$data['translator'] : '').(isset($data['source']) ? ' source='.$data['source'] : ''));

        return response()->json($this->state($book['id']) + ['notStored' => array_values(array_filter(
            ['translator', 'source'], fn ($f) => isset($data[$f]) && trim((string) $data[$f]) !== ''))], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->state($id));
    }

    /** The book's main PDF (multipart "file"); the same checks and limit as the panel's upload. */
    public function uploadPdf(Request $request, string $id): JsonResponse
    {
        $this->books->require($id); // an unknown book is a 404 before the file is looked at
        $request->validate(['file' => ['required', 'file']]);
        $this->media->uploadPdf($this->owner($request), $id, $request->file('file'));
        $this->log($request, 'PDF_UPLOADED', $id);

        return response()->json($this->state($id));
    }

    /** The cover (multipart "file": JPEG, PNG or WebP). */
    public function uploadCover(Request $request, string $id): JsonResponse
    {
        $this->books->require($id);
        $data = $request->validate(['file' => ['required', 'file'], 'language' => ['nullable', 'string', 'max:12']]);
        $this->media->uploadCover($this->owner($request), $id, $request->file('file'), $data['language'] ?? null);
        $this->log($request, 'COVER_UPLOADED', $id);

        return response()->json($this->state($id));
    }

    /** The PDF in another language (multipart: file, language, title). */
    public function uploadEdition(Request $request, string $id): JsonResponse
    {
        $this->books->require($id);
        $data = $request->validate(['file' => ['required', 'file'], 'language' => ['required', 'string', 'max:12'], 'title' => ['nullable', 'string', 'max:300'],
            'author' => ['nullable', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:20000']]);
        $this->media->uploadEdition($this->owner($request), $id, $data['language'], $data['title'] ?? null, $request->file('file'), array_intersect_key($data, array_flip(['author', 'description'])));
        $this->log($request, 'EDITION_UPLOADED', $id, 'language='.$data['language']);

        return response()->json($this->state($id));
    }

    /** «انتشار در فروشگاه»: refused (409 BOOK_HAS_NO_CONTENT) while the book has neither a PDF nor an audiobook. */
    public function publish(Request $request, string $id): JsonResponse
    {
        $owner = $this->owner($request);
        $this->books->require($id);
        $this->media->ensureCover($owner, $id);
        $this->books->publish($owner, $id);
        $this->log($request, 'BOOK_PUBLISHED', $id);

        return response()->json($this->state($id));
    }

    /** FREE (everyone) or GOLD (gold members only), as the panel's book list sets it. */
    public function access(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['access' => ['required', 'string', Rule::in(['FREE', 'GOLD', 'free', 'gold'])]]);
        $book = $this->books->require($id);
        $this->books->setAccess($this->owner($request), [$book->id], strtoupper($data['access']));
        $this->log($request, 'ACCESS_SET', $id, 'access='.strtoupper($data['access']));

        return response()->json($this->state($id));
    }

    // ---------------------------------------------------------------- helpers

    /** What the studio needs to know about a book. */
    private function state(string $id): array
    {
        $view = $this->books->get($id);
        $book = Book::find($view['id']);

        return [
            'id' => $view['id'],
            'title' => $view['title'],
            'author' => $view['author'] ?? null,
            'language' => $view['language'] ?? null,
            'access' => $view['access'],
            'status' => $view['status'],
            'pageCount' => $view['pageCount'] ?? null,
            'hasPdf' => $view['hasPdf'],
            'hasCover' => $view['hasCover'],
            'categories' => $view['categories'] ?? [],
            'tags' => $view['tags'] ?? [],
            'editions' => $view['editions'] ?? [],
            'coverUrl' => $book !== null && $book->has_cover ? PublicUrls::cover($book->id, (int) $book->content_version) : null,
        ];
    }

    private function token(Request $request): StudioToken
    {
        return $request->attributes->get('studio_token');
    }

    private function owner(Request $request): string
    {
        return $this->token($request)->user_id;
    }

    private function log(Request $request, string $action, string $bookId, ?string $details = null): void
    {
        $token = $this->token($request);
        $this->audit->admin($token->user_id, 'STUDIO_'.$action, 'Book', strtolower($bookId), trim('token='.$token->name.' '.($details ?? '')));
        Log::info('studio: '.$action, ['token' => $token->name, 'tokenId' => $token->id, 'book' => strtolower($bookId)]);
    }
}
