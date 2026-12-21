<?php

namespace App\Http\Controllers;

use App\Services\Commerce\PremiumService;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CoreadingMessagesController
{
    public function __invoke(Request $request, string $group, PremiumService $premium): JsonResponse
    {
        $viewer = CurrentUser::requireId();
        abort_unless(Str::isUuid($group), 404);

        if ($request->isMethod('POST')) {
            $data = $request->validate([
                'body' => ['required', 'string', 'max:1500'],
                'clientId' => ['required', 'uuid'],
                'replyTo' => ['nullable', 'integer', 'min:1'],
                'spoiler' => ['sometimes', 'boolean'],
            ]);
            DB::transaction(function () use ($group, $viewer, $data) {
                DB::table('coreading_groups')->where('id', $group)->lockForUpdate()->first();
                $this->requireMembership($group, $viewer);
                $reply = $data['replyTo'] ?? null;
                abort_if($reply !== null && !DB::table('coreading_messages')->where('group_id', $group)->where('id', $reply)->exists(), 422);
                DB::table('coreading_messages')->insertOrIgnore([
                    'group_id' => $group, 'user_id' => $viewer, 'client_id' => $data['clientId'],
                    'reply_to' => $reply, 'body' => trim($data['body']),
                    'spoiler' => $data['spoiler'] ?? false, 'created_at' => now(),
                ]);
            });
        }

        $this->requireMembership($group, $viewer);
        $before = $request->validate(['before' => ['nullable', 'integer', 'min:1']])['before'] ?? null;
        $rows = DB::table('coreading_messages as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('coreading_messages as r', 'r.id', '=', 'm.reply_to')
            ->where('m.group_id', $group)->when($before, fn ($q) => $q->where('m.id', '<', $before))
            ->orderByDesc('m.id')->limit(41)->get(['m.*', 'u.username', 'u.display_name', 'r.body as quoted_body', 'r.spoiler as quoted_spoiler']);
        $items = $rows->take(40);
        return response()->json([
            'items' => $items->reverse()->values()->map(fn ($m) => [
                'id' => (int) $m->id, 'name' => $m->display_name ?: $m->username,
                'me' => $m->user_id === $viewer, 'body' => $m->body, 'spoiler' => (bool) $m->spoiler,
                'quoted' => $m->quoted_spoiler ? null : ($m->quoted_body === null ? null : Str::limit($m->quoted_body, 100)),
                'goldUntil' => $premium->publicGoldUntil($m->user_id),
                'sentAt' => CarbonImmutable::parse($m->created_at, 'UTC')->getTimestampMs(),
            ])->all(),
            'before' => $rows->count() > 40 ? (int) $items->last()->id : null,
        ]);
    }

    private function requireMembership(string $group, string $viewer): void
    {
        abort_unless(DB::table('coreading_members')->where('group_id', $group)
            ->where('user_id', $viewer)->where('accepted', true)->exists(), 404);
    }
}
