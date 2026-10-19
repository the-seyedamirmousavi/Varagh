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
    public function __construct(private readonly CatalogService $catalog)
    {
    }

    /**
     * List published books. Filters: q (title/author), category (slug), author (exact name from
     * /books/authors), format (PDF|AUDIO|BOTH), featured. sort: RECENT (default), TITLE, PRICE_ASC,
     * PRICE_DESC. size is capped at 50.
     */
    public function list(Request $request): JsonResponse
    {
        return response()->json($this->catalog->list(
            $request->query('q'), $request->query('category'), $request->query('author'),
            $this->enum($request, 'format', ['PDF', 'AUDIO', 'BOTH']),
            $request->has('featured') ? $request->boolean('featured') : null,
            $this->enum($request, 'sort', ['RECENT', 'TITLE', 'PRICE_ASC', 'PRICE_DESC']),
            (int) $request->query('page', 0), (int) $request->query('size', 20), CurrentUser::id()));
    }

    public function featured(Request $request): JsonResponse
    {
        return response()->json($this->catalog->featured((int) $request->query('limit', 10), CurrentUser::id()));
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
