<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Services\AuditService;
use App\Services\Identity\UserLookup;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notifications sent from the panel to one phone, one reader or a group. No outside push service is used (it works on
 * phones without Google services too): the app asks for its new messages when it checks in once a day in the
 * background, and whenever it is opened, then shows them as ordinary Android notifications. So a message reaches a
 * phone within about a day, not instantly. Each check-in is also the app's sign of life (see Retention).
 */
final class PushService
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    /** Audiences in the order the panel offers them. */
    public const AUDIENCES = [
        'ALL' => 'همهٔ گوشی‌ها',
        'ACTIVE_7D' => 'فعال در ۷ روز اخیر',
        'INACTIVE_7D' => 'بیش از ۷ روز اپ را باز نکرده‌اند',
        'SIGNED_IN' => 'کسانی که وارد حساب شده‌اند',
        'GOLD' => 'اعضای طلایی',
        'INSTALL' => 'یک گوشی مشخص',
        'USER' => 'یک کاربر (همهٔ گوشی‌هایش)',
    ];

    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * The installations an audience reaches right now.
     *
     * @return list<string>
     */
    public function recipients(string $audience, ?string $detail): array
    {
        $now = Carbon::now('UTC');
        $week = $now->copy()->subDays(7)->format(self::FORMAT);
        $installs = fn () => DB::table('analytics_installs');

        return array_values(array_unique(array_map('strtolower', match ($audience) {
            'ALL' => $installs()->pluck('install_id')->all(),
            'ACTIVE_7D' => $installs()->where('last_seen_at', '>=', $week)->pluck('install_id')->all(),
            'INACTIVE_7D' => $installs()->where('last_seen_at', '<', $week)->pluck('install_id')->all(),
            'SIGNED_IN' => $installs()->whereNotNull('user_id')->pluck('install_id')->all(),
            'GOLD' => $this->goldInstalls($now),
            'INSTALL' => $this->oneInstall($detail),
            'USER' => $installs()->where('user_id', $this->findUser($detail)->id)->pluck('install_id')->all(),
            default => throw ApiException::invalid('INVALID_AUDIENCE', 'Unknown audience'),
        })));
    }

    /** Creates the message and one delivery per phone; returns the message id and how many phones it is for. */
    public function send(string $adminId, string $title, string $body, ?string $bookId, string $audience, ?string $detail, int $days = 7): array
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            throw ApiException::invalid('EMPTY_MESSAGE', 'عنوان و متن اعلان را بنویسید.');
        }
        if ($bookId !== null && $bookId !== '' && ! DB::table('books')->where('id', strtolower($bookId))->exists()) {
            throw ApiException::invalid('BOOK_NOT_FOUND', 'کتابی با این شناسه پیدا نشد.');
        }
        $targets = $this->recipients($audience, $detail);
        if ($targets === []) {
            throw ApiException::invalid('NO_RECIPIENTS', 'این گروه فعلاً هیچ گوشی‌ای ندارد.');
        }
        $now = Carbon::now('UTC');
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $title, $body, $bookId, $audience, $detail, $targets, $now, $adminId, $days) {
            DB::table('push_messages')->insert([
                'id' => $id, 'title' => mb_substr($title, 0, 80), 'body' => mb_substr($body, 0, 400),
                'book_id' => $bookId ? strtolower($bookId) : null, 'audience' => $audience,
                'audience_detail' => in_array($audience, ['INSTALL', 'USER'], true) ? mb_substr((string) $detail, 0, 120) : null,
                'recipients' => count($targets), 'created_by' => $adminId,
                'created_at' => $now->format(self::FORMAT), 'expires_at' => $now->copy()->addDays(max(1, min($days, 30)))->format(self::FORMAT),
            ]);
            foreach (array_chunk($targets, 500) as $chunk) {
                DB::table('push_deliveries')->insert(array_map(fn ($i) => ['message_id' => $id, 'install_id' => $i], $chunk));
            }
        });
        $this->audit->admin($adminId, 'PUSH_SENT', 'PushMessage', $id, mb_substr($title, 0, 60));

        return ['id' => $id, 'recipients' => count($targets)];
    }

    /**
     * What the app shows now: the messages for this phone it has not picked up yet (they are marked as picked up).
     * Asking is also the phone's daily sign of life. With [$deliver] false (notifications are off on the phone) it is
     * only that: the messages stay waiting until the phone can show them.
     *
     * @return list<array{id: string, title: string, body: string, bookId: ?string, sentAt: int}>
     */
    public function inbox(string $installId, bool $deliver = true): array
    {
        $installId = strtolower($installId);
        $now = Carbon::now('UTC')->format(self::FORMAT);
        DB::table('analytics_installs')->where('install_id', $installId)->update(['last_ping_at' => $now]);
        if (! $deliver) {
            return [];
        }
        $rows = DB::table('push_deliveries as d')->join('push_messages as m', 'm.id', '=', 'd.message_id')
            ->where('d.install_id', $installId)->whereNull('d.delivered_at')->where('m.expires_at', '>', $now)
            ->orderBy('m.created_at')->limit(10)
            ->get(['d.id as delivery', 'm.id', 'm.title', 'm.body', 'm.book_id', 'm.voice_id', 'm.coreading_book_id', 'm.created_at']);
        if ($rows->isNotEmpty()) {
            DB::table('push_deliveries')->whereIn('id', $rows->pluck('delivery')->all())->update(['delivered_at' => $now]);
        }

        return $rows->map(fn ($r) => array_filter([
            'id' => $r->id, 'title' => $r->title, 'body' => $r->body, 'bookId' => $r->book_id, 'voiceId' => $r->voice_id ?? null, 'coreadingBookId' => $r->coreading_book_id,
            'sentAt' => Carbon::parse($r->created_at, 'UTC')->getTimestampMs(),
        ], fn ($v) => $v !== null))->values()->all();
    }

    /**
     * An automatic notification to every phone of one reader (what happened to their recordings); [$voiceId] opens a
     * recording when tapped. Nothing is sent when the reader has no phone with the app.
     */
    public function sendToUser(string $userId, string $title, string $body, ?string $voiceId = null, int $days = 7, ?string $bookId = null, ?string $coreadingBookId = null): int
    {
        $targets = DB::table('analytics_installs')->where('user_id', $userId)->pluck('install_id')->map(fn ($i) => strtolower($i))->unique()->values()->all();
        if ($targets === []) {
            return 0;
        }
        $now = Carbon::now('UTC');
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $title, $body, $voiceId, $userId, $targets, $now, $days, $bookId, $coreadingBookId) {
            DB::table('push_messages')->insert([
                'id' => $id, 'title' => mb_substr($title, 0, 80), 'body' => mb_substr($body, 0, 400), 'book_id' => $bookId, 'voice_id' => $voiceId, 'coreading_book_id' => $coreadingBookId,
                'audience' => 'CREATOR', 'audience_detail' => $userId, 'recipients' => count($targets), 'created_by' => null,
                'created_at' => $now->format(self::FORMAT), 'expires_at' => $now->copy()->addDays($days)->format(self::FORMAT),
            ]);
            DB::table('push_deliveries')->insert(array_map(fn ($i) => ['message_id' => $id, 'install_id' => $i], $targets));
        });

        return count($targets);
    }

    /** The reader tapped the notification. Unknown ids are ignored. */
    public function opened(string $installId, string $messageId): void
    {
        DB::table('push_deliveries')->where('install_id', strtolower($installId))->where('message_id', strtolower($messageId))
            ->whereNull('opened_at')->update(['opened_at' => Carbon::now('UTC')->format(self::FORMAT)]);
    }

    /** The newest messages with how many phones picked them up and how many readers tapped them. */
    public function history(int $limit = 30): array
    {
        $messages = DB::table('push_messages')->orderByDesc('created_at')->limit($limit)->get();
        if ($messages->isEmpty()) {
            return [];
        }
        $counts = DB::table('push_deliveries')->whereIn('message_id', $messages->pluck('id')->all())->groupBy('message_id')
            ->selectRaw('message_id, count(delivered_at) as delivered, count(opened_at) as opened')->get()->keyBy('message_id');

        return $messages->map(fn ($m) => [
            'id' => $m->id, 'title' => $m->title, 'body' => $m->body, 'bookId' => $m->book_id,
            'audience' => $m->audience, 'audienceLabel' => self::AUDIENCES[$m->audience] ?? ($m->audience === 'CREATOR' ? 'خودکار: خبر صداها برای سازنده' : $m->audience), 'detail' => $m->audience_detail,
            'recipients' => (int) $m->recipients, 'delivered' => (int) ($counts[$m->id]->delivered ?? 0), 'opened' => (int) ($counts[$m->id]->opened ?? 0),
            'createdAt' => Carbon::parse($m->created_at, 'UTC')->getTimestampMs(), 'expiresAt' => Carbon::parse($m->expires_at, 'UTC')->getTimestampMs(),
        ])->all();
    }

    /** How many phones each audience reaches now (the one-phone and one-reader audiences are left out). */
    public function audienceSizes(): array
    {
        $out = [];
        foreach (array_keys(self::AUDIENCES) as $a) {
            if (! in_array($a, ['INSTALL', 'USER'], true)) {
                $out[$a] = count($this->recipients($a, null));
            }
        }

        return $out;
    }

    private function goldInstalls(Carbon $now): array
    {
        $at = $now->format(self::FORMAT);
        $subs = DB::table('premium_subscriptions')->whereNull('revoked_at')->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))->get(['install_id', 'user_id']);
        $direct = $subs->pluck('install_id')->filter()->all();
        $users = $subs->pluck('user_id')->filter()->unique()->values()->all();
        $viaUser = $users === [] ? [] : DB::table('analytics_installs')->whereIn('user_id', $users)->pluck('install_id')->all();

        return array_merge($direct, $viaUser);
    }

    private function oneInstall(?string $detail): array
    {
        $id = strtolower(trim((string) $detail));
        if (! Str::isUuid($id) || ! DB::table('analytics_installs')->where('install_id', $id)->exists()) {
            throw ApiException::invalid('INSTALL_NOT_FOUND', 'گوشی‌ای با این شناسه پیدا نشد.');
        }

        return [$id];
    }

    /** A reader by id, or as the panel's search finds them: mobile number, e-mail or username. */
    private function findUser(?string $detail): User
    {
        $q = trim((string) $detail);
        $user = Str::isUuid($q) ? User::find(strtolower($q)) : null;
        $user ??= $q === '' ? null : UserLookup::find($q);

        return $user ?? throw ApiException::invalid('USER_NOT_FOUND', 'کاربری با این مشخصات پیدا نشد.');
    }
}
