<?php

namespace App\Http\Controllers;

use App\Services\Commerce\LibraryAccessService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LibraryAccessController extends Controller
{
    public function __construct(private readonly LibraryAccessService $service)
    {
    }

    /** Books the reader owns (their server-side library of purchases). */
    public function purchases(Request $request): JsonResponse
    {
        return response()->json($this->service->purchases(CurrentUser::requireId(), (int) $request->query('page', 0), (int) $request->query('size', 50)));
    }

    /** Does the reader own this book, can they buy it, and which formats exist. */
    public function access(string $id): JsonResponse
    {
        return response()->json($this->service->access(CurrentUser::requireId(), $id));
    }
}
