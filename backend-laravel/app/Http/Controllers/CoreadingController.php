<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Services\Catalog\CatalogService;
use App\Services\Commerce\PremiumService;
use App\Support\CurrentUser;
use App\Support\PublicUrls;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CoreadingController
{
    public function invitations(): JsonResponse
    {
        return response()->json(DB::table('coreading_members as m')
            ->join('coreading_groups as g', 'g.id', '=', 'm.group_id')
            ->join('books as b', 'b.id', '=', 'g.book_id')
            ->join('users as u', 'u.id', '=', 'g.owner_id')
            ->where('m.user_id', CurrentUser::requireId())->where('m.accepted', false)->where('u.enabled', true)
            ->orderByDesc('g.starts_at')->get(['g.id', 'g.name', 'g.book_id as bookId', 'b.title as bookTitle',
                'u.username as ownerUsername', 'u.display_name as ownerName']));
    }

    public function myBooks(): JsonResponse
    {
        $ids = DB::table('coreading_members as m')->join('coreading_groups as g', 'g.id', '=', 'm.group_id')
            ->where('m.user_id', CurrentUser::requireId())->where('m.accepted', true)
            ->distinct()->pluck('g.book_id')->values();

        return response()->json($ids);
    }

    public function __invoke(Request $request, string $id, PremiumService $premium): JsonResponse
    {
        $viewer = CurrentUser::requireId();
        abort_unless(Str::isUuid($id), 404);
        $book = Book::find($id);
        abort_unless($book, 404);
        if (CatalogService::isPrivatePreparationDraft($book)) {
            abort_unless(CatalogService::canPreviewBook($book, $viewer), 404);
        }
        abort_unless($book->isPublishedInStore() || CatalogService::canPreviewBook($book, $viewer)
            || DB::table('library_entries as e')->join('users as u', 'u.id', '=', 'e.user_id')->where('e.book_id', $book->id)
                ->where(fn ($query) => $query->where('e.user_id', $viewer)->orWhere(fn ($public) => $public
                    ->where('u.is_public', true)->where('u.enabled', true)->where('e.status', 'READING')))->exists()
            || DB::table('coreading_members as m')->join('coreading_groups as g', 'g.id', '=', 'm.group_id')
                ->where('g.book_id', $book->id)->where('m.user_id', $viewer)->exists(), 404);

        if ($request->isMethod('POST')) {
            $input = $request->validate([
                'action' => ['required', 'in:create,invite,accept,decline,leave'],
                'groupId' => ['required_unless:action,create', 'nullable', 'uuid'],
                'name' => ['required_if:action,create', 'nullable', 'string', 'max:80'],
                'days' => ['required_if:action,create', 'nullable', 'integer', 'min:2', 'max:90'],
                'username' => ['required_if:action,invite', 'nullable', 'string', 'max:64'],
            ]);
            DB::transaction(fn () => $this->change($book->id, $viewer, $input));
        }

        $groups = DB::table('coreading_groups as g')->join('coreading_members as m', 'm.group_id', '=', 'g.id')
            ->where('g.book_id', $book->id)->where('m.user_id', $viewer)
            ->orderByDesc('g.starts_at')->get(['g.*', 'm.accepted']);
        $owners = DB::table('users')->whereIn('id', $groups->pluck('owner_id'))->get(['id', 'username', 'display_name'])->keyBy('id');
        $invites = $groups->filter(fn ($group) => ! $group->accepted)->values()
            ->map(function ($group) use ($owners) {
                $owner = $owners->get($group->owner_id);
                return ['id' => $group->id, 'name' => $group->name, 'ownerUsername' => $owner?->username,
                    'ownerName' => $owner?->display_name ?: $owner?->username];
            })->all();
        $visible = $groups->filter(fn ($group) => $group->accepted)->values()
            ->map(fn ($group) => $this->group($group, $viewer, $premium))->all();
        return response()->json(['title' => $book->title, 'groups' => $visible, 'invites' => $invites]);
    }

    private function change(string $book, string $viewer, array $input): void
    {
        $members = DB::table('coreading_members');
        if ($input['action'] === 'create') {
            $group = (string) Str::uuid();
            DB::table('coreading_groups')->insert(['id' => $group, 'book_id' => $book, 'owner_id' => $viewer,
                'name' => $input['name'], 'days' => $input['days'], 'starts_at' => now()]);
            $members->insert(['group_id' => $group, 'user_id' => $viewer, 'accepted' => true]);
            if (! empty($input['username'])) {
                $this->invite($group, $book, $viewer, $input['name'], $input['username']);
            }
            return;
        }

        $group = DB::table('coreading_groups')->where('id', $input['groupId'])->where('book_id', $book)->lockForUpdate()->first();
        abort_unless($group, 404);
        $membership = $members->where('group_id', $group->id)->where('user_id', $viewer);
        switch ($input['action']) {
            case 'invite':
                abort_unless($group->owner_id === $viewer, 403);
                $this->invite($group->id, $book, $viewer, $group->name, $input['username']);
                break;
            case 'accept':
                abort_unless($membership->exists(), 404);
                $membership->update(['accepted' => true]);
                break;
            case 'decline':
                $membership->where('accepted', false)->delete();
                break;
            case 'leave':
                abort_if($group->owner_id === $viewer, 403);
                $membership->delete();
                break;
        }
    }

    private function invite(string $group, string $book, string $viewer, string $name, string $username): void
    {
        $user = \App\Services\Identity\UserLookup::byUsername($username);
        abort_unless($user && $user->enabled && $user->is_public && $user->id !== $viewer, 404);
        $bookRecord = Book::find($book);
        if ($bookRecord && CatalogService::isPrivatePreparationDraft($bookRecord)) {
            abort_unless(CatalogService::canPreviewBook($bookRecord, $user->id), 404);
        }
        $added = DB::table('coreading_members')->insertOrIgnore(['group_id' => $group, 'user_id' => $user->id, 'accepted' => false, 'invited_at' => now()]);
        if ($added) {
            app(\App\Services\Notifications\PushService::class)
                ->sendToUser($user->id, 'دعوت به هم‌خوانی', $name, coreadingBookId: $book);
        }
    }

    private function group(object $group, string $viewer, PremiumService $premium): array
    {
        $start = CarbonImmutable::parse($group->starts_at, 'UTC');
        $elapsed = max(0, now()->getTimestamp() - $start->getTimestamp());
        $day = min((int) $group->days, intdiv($elapsed, 86400) + 1);
        $target = $day / $group->days;
        $people = DB::table('coreading_members as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('library_entries as e', fn ($join) => $join->on('e.user_id', '=', 'm.user_id')->where('e.book_id', $group->book_id))
            ->where('m.group_id', $group->id)->where('m.accepted', true)
            ->where('u.enabled', true)
            ->orderBy('u.username')
            ->get(['u.id', 'u.username', 'u.display_name', 'u.avatar_key', 'e.status', 'e.progress_percent'])
            ->map(function ($person) use ($target, $viewer, $premium) {
                $progress = $person->status === 'FINISHED' ? 1.0 : max(0, min(1, (float) $person->progress_percent));
                return [
                    'id' => $person->id, 'username' => $person->username,
                    'name' => $person->display_name ?: $person->username,
                    'avatarUrl' => $person->avatar_key ? PublicUrls::avatar($person->id) : null,
                    'goldUntil' => $premium->publicGoldUntil($person->id),
                    'me' => $person->id === $viewer, 'progress' => $progress,
                    'pace' => $progress + .05 < $target ? 'behind' : ($progress - .05 > $target ? 'ahead' : 'on_track'),
                ];
            })->values()->all();

        return ['id' => $group->id, 'name' => $group->name, 'owner' => $group->owner_id === $viewer,
            'day' => $day, 'days' => (int) $group->days, 'target' => $target, 'members' => $people];
    }
}
