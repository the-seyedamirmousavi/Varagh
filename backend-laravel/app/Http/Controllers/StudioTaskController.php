<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Panel\StudioCommandController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudioTaskController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return app(AutomaticTaskController::class)($request);
    }

    public function status(Request $request): JsonResponse
    {
        $counts = DB::table('studio_book_work')->where('lease_until','>',now())->whereNotNull('auto_kind')
            ->groupBy('auto_kind')->selectRaw('auto_kind, COUNT(DISTINCT lease_id) as tasks, COUNT(*) as books')->get();
        return response()->json(['mode'=>'automatic','active'=>$counts])->header('Cache-Control','no-store');
    }

    public function researchSource(Request $request, string $id, \App\Services\Catalog\GutenbergSourceLookup $lookup): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $data = $request->validate([
            'online' => ['sometimes', 'boolean'],
            'title' => ['nullable', 'required_with:author', 'string', 'max:300'],
            'author' => ['nullable', 'required_with:title', 'string', 'max:200'],
        ]);
        $book = \App\Models\Book::where('origin', 'CATALOG')->whereKey($id)->firstOrFail();

        return response()->json($lookup->find($book, $data['title'] ?? null, $data['author'] ?? null, $request->boolean('online')))
            ->header('Cache-Control', 'no-store');
    }

    public function prompt(Request $request, string $stage): JsonResponse
    {
        abort_unless(is_string($request->attributes->get('developer_token_id')), 403);
        $controller = \App\Http\Controllers\Panel\StudioCommandController::class;
        abort_unless(isset($controller::PROMPT_STAGES[$stage]), 404);

        return response()->json(['prompt' => $controller::definitions()[$stage]['prompt'] ?? null])
            ->header('Cache-Control', 'no-store');
    }

}
