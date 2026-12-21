<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\CurrentUser;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReceivedActivityController
{
    public function __invoke(Request $request): JsonResponse
    {
        $viewer = CurrentUser::requireId();
        $offset = (int) ($request->validate(['offset' => ['nullable', 'integer', 'min:0', 'max:100000']])['offset'] ?? 0);
        $highlights = fn () => DB::table('public_book_highlights as h')
            ->join('books as b', 'b.id', '=', 'h.book_id')->where('h.user_id', $viewer)
            ->whereNull('h.parent_id')->where('b.origin', 'CATALOG')->where('b.status', 'PUBLISHED');
        $likes = $highlights()->join('public_highlight_likes as l', 'l.highlight_id', '=', 'h.id')
            ->where('l.user_id', '<>', $viewer)
            ->selectRaw("'LIKE' as kind, h.id as event_id, l.user_id as actor_id, b.id as target_id, b.title, null as detail, l.created_at as happened_at");
        $replies = $highlights()->join('public_book_highlights as r', 'r.parent_id', '=', 'h.id')
            ->join('users as author', 'author.id', '=', 'r.user_id')
            ->where('author.enabled', true)->where('author.is_public', true)->where('r.user_id', '<>', $viewer)
            ->selectRaw("'REPLY' as kind, r.id as event_id, r.user_id as actor_id, b.id as target_id, b.title, r.body as detail, r.created_at as happened_at");
        $invites = DB::table('coreading_members as m')->join('coreading_groups as g', 'g.id', '=', 'm.group_id')
            ->join('books as b', 'b.id', '=', 'g.book_id')->where('m.user_id', $viewer)->where('g.owner_id', '<>', $viewer)
            ->where('b.origin', 'CATALOG')->where('b.status', 'PUBLISHED')
            ->selectRaw("case when m.accepted = 1 then 'INVITE_ACCEPTED' else 'INVITE' end as kind, g.id as event_id, g.owner_id as actor_id, b.id as target_id, b.title, g.name as detail, coalesce(m.invited_at, g.starts_at) as happened_at");
        $follows = DB::table('follows')->where('followee_id', $viewer)
            ->selectRaw("'FOLLOW' as kind, follower_id as event_id, follower_id as actor_id, null as target_id, null as title, null as detail, created_at as happened_at");
        $voices = DB::table('creator_notifications as n')->join('voice_works as w', 'w.id', '=', 'n.work_id')
            ->where('n.user_id', $viewer)->whereIn('n.kind', ['LIKE', 'REVIEW', 'COMMENT', 'REPLY'])->where('w.status', 'PUBLISHED')
            ->selectRaw("case when n.kind = 'LIKE' then 'VOICE_LIKE' else 'VOICE_COMMENT' end as kind, cast(n.id as char) as event_id, n.actor_id, w.id as target_id, w.title, n.detail, n.created_at as happened_at");
        $page = DB::query()->fromSub($likes->unionAll($replies)->unionAll($invites)->unionAll($follows)->unionAll($voices), 'activity')
            ->orderByRaw('case when happened_at is null then 1 else 0 end')->orderByDesc('happened_at')
            ->orderBy('kind')->orderBy('event_id')->orderBy('actor_id')->offset($offset)->limit(31)->get();
        $actors = User::whereIn('id', $page->pluck('actor_id')->filter())->where('enabled', true)->where('is_public', true)->get()->keyBy('id');

        return response()->json([
            'items' => $page->take(30)->map(fn ($event) => [
                'id' => $event->kind.':'.$event->event_id.':'.$event->actor_id,
                'kind' => $event->kind,
                'actor' => $actors->get($event->actor_id)?->publicDisplayName(),
                'actorUsername' => $actors->get($event->actor_id)?->username,
                'actorAvatar' => $actors->get($event->actor_id)?->avatar_key ? \App\Support\PublicUrls::avatar($event->actor_id) : null,
                'targetId' => $event->target_id,
                'title' => $event->title,
                'body' => $event->detail,
                'createdAt' => $event->happened_at === null ? null : Util::ms(Carbon::parse($event->happened_at, 'UTC')),
            ])->values(),
            'nextOffset' => $page->count() > 30 ? $offset + 30 : null,
        ]);
    }
}
