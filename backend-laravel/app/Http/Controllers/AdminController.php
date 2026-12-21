<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Order;
use App\Services\Admin\AdminBookService;
use App\Models\User;
use App\Services\Admin\AdminMediaService;
use App\Services\Admin\AdminUserService;
use App\Services\Admin\BookImporter;
use App\Services\Commerce\EntitlementService;
use App\Services\Commerce\OrderService;
use App\Services\Commerce\Payment\PaymentService;
use App\Services\Identity\UserLookup;
use App\Services\Media\ContentService;
use App\Services\Media\RangeFileResponse;
use App\Support\ApiException;
use App\Support\CurrentUser;
use App\Support\Util;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Administration API. Every route under /v1/admin requires the ADMIN role (enforced by the "admin" middleware). */
class AdminController extends Controller
{
    public function __construct(
        private readonly AdminBookService $books,
        private readonly AdminMediaService $media,
        private readonly ContentService $content,
        private readonly OrderService $orderService,
        private readonly PaymentService $payments,
        private readonly EntitlementService $entitlements,
    ) {
    }

    // ---------------------------------------------------------------- books

    /** List all books including drafts. */
    public function list(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['DRAFT', 'PUBLISHED', 'ARCHIVED'])]]);

        return response()->json($this->books->list($request->query('q'), $data['status'] ?? null,
            (int) $request->query('page', 0), (int) $request->query('size', 20)));
    }

    /** Create a book (as a draft). */
    public function create(Request $request): JsonResponse
    {
        $book = $this->books->create(CurrentUser::requireId(), $this->bookRequest($request));
        $this->media->ensureCover(CurrentUser::requireId(), $book['id']); // a generated cover until a real one is uploaded

        return response()->json($this->books->get($book['id']), 201);
    }

    /** Replaces the cover with a new randomly generated one (gradient with soft circles). */
    public function generateCover(string $id): JsonResponse
    {
        return response()->json($this->media->generateCover(CurrentUser::requireId(), $id, true));
    }

    public function get(string $id): JsonResponse
    {
        return response()->json($this->books->get($id));
    }

    /** Update a book's metadata and who may read it. */
    public function update(Request $request, string $id): JsonResponse
    {
        return response()->json($this->books->update(CurrentUser::requireId(), $id, $this->bookRequest($request)));
    }

    /** Publish: the book becomes visible and purchasable. */
    public function publish(string $id): JsonResponse
    {
        $privatePreparation = \Illuminate\Support\Facades\Schema::hasTable('book_preparation_requests')
            && \Illuminate\Support\Facades\DB::table('books')->where('id', $id)->where('status', 'DRAFT')
                ->where(fn ($draft) => $draft->whereExists(fn ($lease) => $lease->selectRaw('1')->from('studio_book_work')
                    ->whereColumn('studio_book_work.book_id', 'books.id')->whereNotNull('preparation_language'))
                    ->orWhereExists(fn ($request) => $request->selectRaw('1')->from('book_preparation_requests as preparations')
                        ->join('library_entries', 'library_entries.id', '=', 'preparations.entry_id')
                        ->whereColumn('library_entries.book_id', 'books.id')))
                ->exists();
        if ($privatePreparation) {
            // The preparation lease completes the request without making the draft public.
            return response()->json($this->books->get($id));
        }

        $this->media->ensureCover(CurrentUser::requireId(), $id);

        return response()->json($this->books->publish(CurrentUser::requireId(), $id));
    }

    /** Unpublish: hidden from the store, owners keep access. */
    public function unpublish(string $id): JsonResponse
    {
        return response()->json($this->books->unpublish(CurrentUser::requireId(), $id));
    }

    public function archive(string $id): JsonResponse
    {
        return response()->json($this->books->archive(CurrentUser::requireId(), $id));
    }

    /** Delete a book that was never ordered. */
    public function delete(string $id): Response
    {
        $this->books->delete(CurrentUser::requireId(), $id);

        return response()->noContent();
    }

    /** Turn the audiobook on or off for this book, independently of everything else. */
    public function audiobook(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        return response()->json($this->books->setAudiobookEnabled(CurrentUser::requireId(), $id, (bool) $data['enabled']));
    }

    private function bookRequest(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:300'],
            'author' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'],
            'language' => ['nullable', 'string', 'regex:/^[a-z]{2,3}$/'],
            'pageCount' => ['nullable', 'integer', 'min:1'],
            'gutenbergId' => ['sometimes', 'nullable', 'integer', 'min:1',
                Rule::unique('books', 'gutenberg_id')->ignore($request->route('id'))],
            'access' => ['nullable', 'string', Rule::in(['FREE', 'GOLD', 'free', 'gold'])],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'min:1', 'max:60'],
            'tags' => ['nullable', 'array', 'max:30'],
            'tags.*' => ['string', 'min:1', 'max:40'],
            'featured' => ['nullable', 'boolean'],
            'audiobookEnabled' => ['nullable', 'boolean'],
        ]);
    }

    // ---------------------------------------------------------------- files

    /** Upload or replace the PDF (multipart field "file"); bumps contentVersion. */
    public function uploadPdf(Request $request, string $id): JsonResponse
    {
        return response()->json($this->media->uploadPdf(CurrentUser::requireId(), $id, $request->file('file')));
    }

    public function removePdf(string $id): JsonResponse
    {
        return response()->json($this->media->removePdf(CurrentUser::requireId(), $id));
    }

    /** Add or replace the edition in another language. Multipart: language, file, title (optional). */
    public function uploadEdition(Request $request, string $id): JsonResponse
    {
        $language = $request->input('language');
        $title = $request->input('title');
        $metadata = $request->validate(['author' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000']]);

        return response()->json($this->media->uploadEdition(CurrentUser::requireId(), $id,
            is_string($language) ? $language : null, is_string($title) ? $title : null, $request->file('file'), $metadata));
    }

    /** Add or replace the banner poster in one language. Multipart: language, file. */
    public function uploadPoster(Request $request, string $id): JsonResponse
    {
        $language = $request->input('language');

        return response()->json($this->media->uploadPoster(CurrentUser::requireId(), $id, is_string($language) ? $language : null, $request->file('file')));
    }

    public function removePoster(string $id, string $language): JsonResponse
    {
        return response()->json($this->media->removePoster(CurrentUser::requireId(), $id, $language));
    }

    public function removeEdition(string $id, string $language): JsonResponse
    {
        return response()->json($this->media->removeEdition(CurrentUser::requireId(), $id, $language));
    }

    /** Upload or replace the cover image (JPEG, PNG or WebP). */
    public function uploadCover(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['language' => ['nullable', 'string', 'max:12']]);

        return response()->json($this->media->uploadCover(CurrentUser::requireId(), $id, $request->file('file'), $data['language'] ?? null));
    }

    /** Cover preview for admins, including drafts. */
    public function coverPreview(string $id): BinaryFileResponse
    {
        $f = $this->content->coverForAdmin($id);

        return new BinaryFileResponse($f['path'], 200, ['Content-Type' => $f['contentType']], false, null, false, false);
    }

    /** Add an audio track (multipart: file, title, durationMs, optional position, optional chapters as JSON). */
    public function addTrack(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string'],
            'durationMs' => ['required', 'integer'],
            'position' => ['nullable', 'integer'],
            'chapters' => ['nullable', 'string'],
        ]);

        return response()->json($this->media->addTrack(CurrentUser::requireId(), $id, $request->file('file'), $data['title'],
            (int) $data['durationMs'], isset($data['position']) ? (int) $data['position'] : null, $this->parseChapters($data['chapters'] ?? null)));
    }

    public function updateTrack(Request $request, string $id, string $trackId): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'min:1', 'max:200'],
            'durationMs' => ['nullable', 'integer', 'min:1'],
            'chapters' => ['nullable', 'array', 'max:500'],
            'chapters.*.title' => ['required_with:chapters', 'string'],
            'chapters.*.startMs' => ['required_with:chapters', 'integer'],
        ]);

        return response()->json($this->media->updateTrack(CurrentUser::requireId(), $id, $trackId, $data));
    }

    public function reorder(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['trackIds' => ['required', 'array', 'min:1'], 'trackIds.*' => ['required', 'uuid']]);

        return response()->json($this->media->reorderTracks(CurrentUser::requireId(), $id, array_map('strtolower', $data['trackIds'])));
    }

    public function deleteTrack(string $id, string $trackId): JsonResponse
    {
        return response()->json($this->media->deleteTrack(CurrentUser::requireId(), $id, $trackId));
    }

    private function parseChapters(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || ($decoded !== [] && ! array_is_list($decoded))) {
            throw ApiException::invalid('INVALID_CHAPTERS', 'chapters must be a JSON array of {title, startMs}');
        }

        return $decoded;
    }

    // ---------------------------------------------------------------- automatic add, pricing, readers

    /**
     * Add many books at once from PDF files (multipart field "files[]"). Title, author and page count are read
     * from each file; access, categories and "publish" apply to all. Files already in the catalog are
     * skipped. Answers per file: created, skipped or failed.
     */
    public function importBooks(Request $request, BookImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*' => ['file'],
            'access' => ['nullable', 'string', Rule::in(['FREE', 'GOLD', 'free', 'gold'])],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'publish' => ['nullable', 'boolean'],
            'author' => ['nullable', 'string', 'max:200'],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'max:60'],
            'covers' => ['nullable', 'array'],
            'covers.*' => ['file'],
        ]);
        $options = [
            'access' => strtoupper($data['access'] ?? 'FREE'), 'publish' => (bool) ($data['publish'] ?? false),
            'author' => $data['author'] ?? null, 'categories' => $data['categories'] ?? [],
        ];
        $results = [];
        foreach ($request->file('files') as $i => $file) {
            $cover = $request->file("covers.$i");
            $results[] = ['file' => $file->getClientOriginalName()] + $importer->importFile(
                CurrentUser::requireId(), $file->getRealPath(), $file->getClientOriginalName(), $options, $cover?->getRealPath());
        }

        return response()->json(['results' => $results], 200);
    }

    /** Import every PDF in a folder that exists on the server (admin only). Body: {path, access?, publish?, ...}. */
    public function importFolder(Request $request, BookImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'path' => ['required', 'string', 'max:500'],
            'access' => ['nullable', 'string', Rule::in(['FREE', 'GOLD', 'free', 'gold'])], 'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'publish' => ['nullable', 'boolean'], 'categories' => ['nullable', 'array'], 'categories.*' => ['string', 'max:60'],
        ]);

        return response()->json(['results' => $importer->importDirectory(CurrentUser::requireId(), $data['path'], [
            'access' => strtoupper($data['access'] ?? 'FREE'),
            'publish' => (bool) ($data['publish'] ?? false), 'categories' => $data['categories'] ?? [],
        ])]);
    }

    /** Who may read several books: {bookIds[], access: FREE|GOLD}. */
    public function access(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bookIds' => ['required', 'array', 'min:1', 'max:500'], 'bookIds.*' => ['uuid'],
            'access' => ['required', Rule::in(['FREE', 'GOLD'])],
        ]);

        return response()->json($this->books->setAccess(CurrentUser::requireId(), array_map('strtolower', $data['bookIds']), $data['access']));
    }

    public function users(Request $request, AdminUserService $users): JsonResponse
    {
        return response()->json($users->list($request->query('q'), (int) $request->query('page', 0), (int) $request->query('size', 20)));
    }

    /** Switch an account on or off and/or give or take the administrator role: {enabled?, admin?}. */
    public function updateUser(Request $request, AdminUserService $users, string $id): JsonResponse
    {
        $data = $request->validate(['enabled' => ['nullable', 'boolean'], 'admin' => ['nullable', 'boolean']]);
        $id = Util::uuid($id);
        $view = null;
        if (isset($data['enabled'])) {
            $view = $users->setEnabled(CurrentUser::requireId(), $id, (bool) $data['enabled']);
        }
        if (isset($data['admin'])) {
            $view = $users->setAdmin(CurrentUser::requireId(), $id, (bool) $data['admin']);
        }

        return response()->json($view ?? ['id' => $id]);
    }

    // ---------------------------------------------------------------- categories

    public function createCategory(Request $request): JsonResponse
    {
        $c = $this->books->createCategory(CurrentUser::requireId(), $this->categoryRequest($request));

        return response()->json(['slug' => $c->slug, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en], 201);
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        $c = $this->books->updateCategory(CurrentUser::requireId(), $id, $this->categoryRequest($request));

        return response()->json(['slug' => $c->slug, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en]);
    }

    public function deleteCategory(string $id): Response
    {
        $this->books->deleteCategory(CurrentUser::requireId(), $id);

        return response()->noContent();
    }

    private function categoryRequest(Request $request): array
    {
        return $request->validate([
            'slug' => ['required', 'string', 'regex:/^[a-z0-9-]{1,60}$/'],
            'nameFa' => ['required', 'string', 'max:80'],
            'nameEn' => ['required', 'string', 'max:80'],
            'sortOrder' => ['nullable', 'integer'],
        ]);
    }

    // ---------------------------------------------------------------- orders, refunds, entitlements

    /** All orders, newest first. */
    public function orders(Request $request): JsonResponse
    {
        $page = Util::clampPage((int) $request->query('page', 0));
        $size = Util::clampSize((int) $request->query('size', 20), 100);
        $query = Order::orderByDesc('created_at');
        $total = (clone $query)->count();

        return response()->json(Util::page($query->forPage($page + 1, $size)->get()->map(fn (Order $o) => $this->orderService->view($o))->all(), $page, $size, $total));
    }

    /**
     * Record a refund: the order becomes REFUNDED and the entitlement is revoked. Money is returned in the
     * payment gateway's panel; this keeps the books and access in sync.
     */
    public function refund(Request $request, string $id): Response
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $this->payments->refund(CurrentUser::requireId(), $id, $data['reason'] ?? null);

        return response()->noContent();
    }

    /** Grant a book to a reader without payment (e.g. a gift or support case). */
    public function grant(Request $request): Response
    {
        $data = $request->validate(['email' => ['required', 'string', 'email'], 'bookId' => ['required', 'uuid']]);
        $user = UserLookup::byEmail($data['email']) ?? throw ApiException::notFound('USER_NOT_FOUND', 'No account with this e-mail');
        $this->entitlements->assertNotBlocked($user->id, strtolower($data['bookId']));
        $this->entitlements->grant($user->id, strtolower($data['bookId']), null, 'ADMIN_GRANT');

        return response()->noContent();
    }

    /** Revoke a reader's access to a book. */
    public function revoke(Request $request, string $userId, string $bookId): Response
    {
        $this->entitlements->revoke(Util::uuid($userId), Util::uuid($bookId), $request->query('reason') ?? 'admin');

        return response()->noContent();
    }

    /** Everything a reader has: purchases, gifts, revoked and blocked books. */
    public function userEntitlements(string $userId): JsonResponse
    {
        $userId = Util::uuid($userId);
        User::find($userId) ?? throw ApiException::notFound('USER_NOT_FOUND', 'User not found');

        return response()->json($this->entitlements->listForUser($userId));
    }

    /** Readers who have (or had, or are blocked from) one book. */
    public function bookAccess(string $id): JsonResponse
    {
        return response()->json($this->entitlements->listForBook(Util::uuid($id), 200));
    }

    /**
     * Close a reader's access to a book by hand, with an optional reason ({reason}). Works for owned and not-owned
     * books alike (also free ones), and keeps the reader from buying or claiming it again until unblocked.
     */
    public function blockAccess(Request $request, string $userId, string $bookId): Response
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $userId = Util::uuid($userId);
        User::find($userId) ?? throw ApiException::notFound('USER_NOT_FOUND', 'User not found');
        $this->entitlements->block(CurrentUser::requireId(), $userId, Util::uuid($bookId), $data['reason'] ?? null);

        return response()->noContent();
    }

    /** Lift a block: a purchase or gift is active again, a refunded one stays revoked. */
    public function unblockAccess(string $userId, string $bookId): Response
    {
        $this->entitlements->unblock(CurrentUser::requireId(), Util::uuid($userId), Util::uuid($bookId));

        return response()->noContent();
    }

    /** Audit trail of one entity, e.g. an order id. */
    public function audit(Request $request): JsonResponse
    {
        $data = $request->validate(['entityType' => ['required', 'string'], 'entityId' => ['required', 'string']]);
        $rows = AuditLog::where('entity_type', $data['entityType'])->where('entity_id', $data['entityId'])->orderBy('occurred_at')->get();

        return response()->json($rows->map(fn (AuditLog $a) => [
            'id' => $a->id, 'occurredAt' => Util::ms($a->occurred_at), 'actorId' => $a->actor_id, 'actorType' => $a->actor_type,
            'action' => $a->action, 'entityType' => $a->entity_type, 'entityId' => $a->entity_id, 'details' => $a->details,
        ])->all());
    }
}
