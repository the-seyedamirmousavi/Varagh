<?php

namespace App\Http\Controllers;

use App\Services\Catalog\CatalogService;
use App\Support\ApiException;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public store catalog. Anonymous callers get metadata; signed-in callers additionally get the "owned"
 * flag. Drafts and archived books are indistinguishable from non-existent ones (404).
 */
class CatalogController extends Controller
{
    public function publishReaderBook(Request $request, \App\Services\Admin\AdminMediaService $media): JsonResponse
    {
        $input = $request->validate([
            'title' => ['required', 'string', 'max:300'],
            'author' => ['nullable', 'string', 'max:200'],
            'description' => ['required_with:priceToman', 'nullable', 'string', 'max:5000'],
            'priceToman' => ['nullable', 'integer', 'min:1000', 'max:10000000'],
            'genre' => ['required_with:priceToman', 'nullable', 'string', 'exists:categories,slug'],
            'cover' => ['required_with:priceToman', 'nullable', 'file', 'mimes:jpeg,png', 'max:5120'],
            'rights' => ['accepted'],
            'file' => ['required', 'file', 'max:25600'],
        ]);

        return response()->json($media->publishReaderBook(\App\Support\CurrentUser::requireId(), $input, $request->file('file'), $request->file('cover')), 201);
    }

    public function editReaderBook(Request $request, string $id, \App\Services\Catalog\ReaderBookListing $listings): JsonResponse
    {
        $listings->update(CurrentUser::requireId(), $id, $request->validate(\App\Services\Catalog\ReaderBookListing::RULES));

        return response()->json(['id' => $id]);
    }

    public function __construct(private readonly CatalogService $catalog)
    {
    }

    public function preparations(Request $request, \App\Services\Catalog\PreparationAvailability $availability): JsonResponse
    {
        $data = $request->validate(['bookId' => ['nullable', 'uuid']]);

        return response()->json(['items' => $availability->active($data['bookId'] ?? null)])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * List published books. Filters: q (title/author), category (slug), author (exact name from
     * /books/authors), format (PDF|AUDIO|BOTH), featured. sort: RECENT (default), TITLE, EDITION_DESC, PRICE_ASC,
     * PRICE_DESC. size is capped at 50.
     */
    public function list(Request $request): JsonResponse
    {
        $filters = $request->validate(['authorId' => ['sometimes', 'uuid']]);
        return response()->json($this->catalog->list(
            $request->query('q'), $request->query('category'), $request->query('author'),
            $this->enum($request, 'format', ['PDF', 'AUDIO', 'BOTH']),
            $request->has('featured') ? $request->boolean('featured') : null,
            $this->enum($request, 'sort', ['RECENT', 'TITLE', 'PRICE_ASC', 'PRICE_DESC', 'EDITION_DESC', 'UNDISCOVERED']),
            (int) $request->query('page', 0), (int) $request->query('size', 20), CurrentUser::id(), $filters['authorId'] ?? null))
            ->header('Cache-Control', 'private, no-store');
    }

    public function featured(Request $request): JsonResponse
    {
        return response()->json($this->catalog->featured((int) $request->query('limit', 10), CurrentUser::id()));
    }

    public function banners(Request $request): JsonResponse
    {
        return response()->json($this->catalog->banners((int) $request->query('limit', 8), CurrentUser::id()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function recent(Request $request): JsonResponse
    {
        return response()->json($this->catalog->recent((int) $request->query('limit', 10), CurrentUser::id()));
    }

    /** Search book metadata (library "add a book" flow). */
    public function search(Request $request): JsonResponse
    {
        if (! $request->has('q')) {
            throw ApiException::badRequest('BAD_REQUEST', 'Malformed request');
        }

        return response()->json($this->catalog->searchMeta((string) $request->query('q')));
    }

    public function detail(string $id): JsonResponse
    {
        return response()->json($this->catalog->detail($id, CurrentUser::id()));
    }

    /** Authors of published books with their book counts (for the author filter). */
    public function authors(): JsonResponse
    {
        return response()->json($this->catalog->authors());
    }

    public function categories(): JsonResponse
    {
        return response()->json($this->catalog->categories());
    }

    /** @param  list<string>  $allowed */
    private function enum(Request $request, string $param, array $allowed): ?string
    {
        $value = $request->query($param);
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $upper = strtoupper(trim((string) $value));
        if (! in_array($upper, $allowed, true)) {
            throw ApiException::invalid('INVALID_'.strtoupper($param), "Unsupported {$param}: {$value}");
        }

        return $upper;
    }
}
