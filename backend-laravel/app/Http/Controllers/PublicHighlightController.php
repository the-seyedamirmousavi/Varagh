<?php

namespace App\Http\Controllers;

use App\Services\Catalog\CatalogService;
use App\Services\Commerce\PremiumService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicHighlightController
{
    public function like(Request $request, string $id): JsonResponse
    {
        $viewer = CurrentUser::requireId();
        $data = $request->validate(['liked' => ['required', 'boolean']]);
        abort_unless(Str::isUuid($id), 404);
        $bookId = DB::table('public_book_highlights as h')->join('users as u', 'u.id', '=', 'h.user_id')
            ->where('h.id', $id)->whereNull('h.parent_id')->where('u.enabled', true)
            ->where(fn ($query) => $query->where('u.is_public', true)->orWhere('u.id', $viewer))->value('h.book_id');
        abort_unless(is_string($bookId), 404);
        app(CatalogService::class)->visibleBookForReader($bookId, $viewer);

        $key = ['highlight_id' => $id, 'user_id' => $viewer];
        if ($data['liked']) {
            DB::table('public_highlight_likes')->insertOrIgnore($key + ['created_at' => now()]);
        } else {
            DB::table('public_highlight_likes')->where($key)->delete();
        }

        return response()->json(['liked' => (bool) $data['liked'],
            'likes' => DB::table('public_highlight_likes')->where('highlight_id', $id)->count()]);
    }

    public function __invoke(Request $request, string $id, PremiumService $premium): JsonResponse
    {
        $viewer = $request->isMethod('POST') ? CurrentUser::requireId() : CurrentUser::id();
        app(CatalogService::class)->visibleBookForReader($id, $viewer);
        $input = $request->validate([
            'edition' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'page' => ['required', 'integer', 'min:0', 'max:100000'],
            'body' => ['nullable', 'string', 'max:1500'],
            'parentId' => ['nullable', 'uuid'],
            'rects' => ['nullable', 'array', 'max:100'],
            'rects.*' => ['array', 'size:4'],
            'rects.*.*' => ['required', 'numeric', 'between:0,1'],
        ]);
        $onPage = fn () => DB::table('public_book_highlights')->where('book_id', $id)->where('edition_hash', $input['edition'])->where('page', $input['page']);
        if ($request->isMethod('POST')) {
            $body = trim($input['body'] ?? '');
            abort_if($body === '', 422);
            $parent = $input['parentId'] ?? null;
            $rects = $input['rects'] ?? [];
            if ($parent !== null) {
                abort_unless($onPage()->where('id', $parent)->whereNull('parent_id')
                    ->whereIn('user_id', DB::table('users')->select('id')->where('enabled', true)
                        ->where(fn ($users) => $users->where('is_public', true)->orWhere('id', $viewer)))->exists(), 404);
                $rects = [];
            } else {
                abort_unless($rects !== [], 422);
                foreach ($rects as $rect) {
                    abort_unless(array_is_list($rect) && $rect[0] < $rect[2] && $rect[1] < $rect[3], 422);
                }
            }
            DB::table('public_book_highlights')->insert([
                'id' => (string) Str::uuid(), 'book_id' => $id, 'user_id' => $viewer,
                'parent_id' => $parent, 'edition_hash' => $input['edition'], 'page' => $input['page'], 'body' => $body,
                'rects' => json_encode($rects, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }
        $visible = fn () => $onPage()->join('users as u', 'u.id', '=', 'public_book_highlights.user_id')
            ->where('u.enabled', true)->where(fn ($users) => $users->where('u.is_public', true)
                ->when($viewer !== null, fn ($query) => $query->orWhere('u.id', $viewer)));
        $fields = ['public_book_highlights.*', 'u.username', 'u.display_name', 'u.is_ai', 'u.avatar_key'];
        $notes = $visible()->whereNull('parent_id')->orderByDesc('public_book_highlights.created_at')->limit(60)->get($fields);
        $replies = $visible()->whereIn('parent_id', $notes->pluck('id'))->orderBy('public_book_highlights.created_at')->get($fields)->groupBy('parent_id');
        $present = fn ($note) => [
            'id' => $note->id, 'name' => ($note->display_name ?: $note->username).($note->is_ai ? ' · AI' : ''), 'username' => $note->username,
            'body' => $note->body, 'rects' => json_decode($note->rects ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'avatarUrl' => $note->avatar_key ? \App\Support\PublicUrls::avatar($note->user_id) : null,
            'goldUntil' => $premium->publicGoldUntil($note->user_id),
        ];
        return response()->json($notes->map(fn ($note) => $present($note)
            + ['replies' => ($replies[$note->id] ?? collect())->map($present)->values()])->values());
    }
}
