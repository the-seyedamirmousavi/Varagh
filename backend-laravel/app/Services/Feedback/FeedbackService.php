<?php

namespace App\Services\Feedback;

use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * What readers think: a rating, a kind (suggestion, criticism, a problem, praise) and their own words, sent from the
 * survey the app shows now and then or from Settings at any time. The panel chooses when the survey appears (after how
 * many days of use, how often, with which question) and reads the answers.
 */
final class FeedbackService
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public const CATEGORIES = [
        'SUGGESTION' => 'پیشنهاد', 'CRITICISM' => 'انتقاد', 'BUG' => 'مشکل یا خطا', 'PRAISE' => 'تعریف', 'OTHER' => 'دیگر',
    ];

    public const DEFAULTS = ['enabled' => true, 'firstAfterDays' => 14, 'everyDays' => 45, 'question' => 'ورق را تا اینجا چطور دیدید؟'];

    /** At most this many messages from one phone a day (a stuck button must not flood the panel). */
    private const DAILY_LIMIT = 5;

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** @return array{enabled: bool, firstAfterDays: int, everyDays: int, question: string} */
    public function settings(): array
    {
        try {
            $raw = Schema::hasTable('app_settings') ? DB::table('app_settings')->where('key', 'survey')->value('value') : null;
        } catch (Throwable) {
            $raw = null;
        }
        $s = array_merge(self::DEFAULTS, is_string($raw) ? (json_decode($raw, true) ?: []) : []);

        return ['enabled' => (bool) $s['enabled'], 'firstAfterDays' => max(1, (int) $s['firstAfterDays']),
            'everyDays' => max(1, (int) $s['everyDays']), 'question' => (string) $s['question']];
    }

    public function saveSettings(string $adminId, bool $enabled, int $firstAfterDays, int $everyDays, string $question): void
    {
        $value = ['enabled' => $enabled, 'firstAfterDays' => min(max($firstAfterDays, 1), 365), 'everyDays' => min(max($everyDays, 1), 365),
            'question' => mb_substr(trim($question) ?: self::DEFAULTS['question'], 0, 120)];
        DB::table('app_settings')->updateOrInsert(['key' => 'survey'], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => Carbon::now()->format(self::FORMAT)]);
        $this->audit->admin($adminId, 'SURVEY_SETTINGS_SAVED', 'AppSettings', null, $enabled ? 'on' : 'off');
    }

    /** A reader's answer. At least a rating or a few words; the phone's model and version come from its install row. */
    public function submit(?string $installId, ?string $userId, ?int $rating, ?string $category, ?string $message, string $trigger, ?string $appVersion, ?string $screen): int
    {
        $message = $message === null ? null : mb_substr(trim($message), 0, 2000);
        if (($rating === null || $rating < 1) && ($message === null || $message === '')) {
            throw ApiException::invalid('EMPTY_FEEDBACK', 'Give a rating or write a few words');
        }
        if ($rating !== null && ($rating < 1 || $rating > 5)) {
            throw ApiException::invalid('INVALID_RATING', 'Rating must be 1 to 5');
        }
        $category = $category === null ? null : strtoupper($category);
        if ($category !== null && ! array_key_exists($category, self::CATEGORIES)) {
            $category = 'OTHER';
        }
        $now = Carbon::now('UTC');
        if ($installId !== null && DB::table('feedback')->where('install_id', $installId)
            ->where('created_at', '>=', $now->copy()->subDay()->format(self::FORMAT))->count() >= self::DAILY_LIMIT) {
            throw ApiException::tooMany('FEEDBACK_LIMIT', 'Thank you! Please send more tomorrow');
        }
        $install = $installId === null ? null : DB::table('analytics_installs')->where('install_id', $installId)->first(['device_model', 'app_version']);

        return (int) DB::table('feedback')->insertGetId([
            'install_id' => $installId, 'user_id' => $userId, 'rating' => $rating ?: null, 'category' => $category,
            'message' => $message !== '' ? $message : null, 'trigger' => in_array($trigger, ['periodic', 'settings'], true) ? $trigger : 'settings',
            'app_version' => $appVersion !== null ? mb_substr($appVersion, 0, 32) : $install?->app_version,
            'device_model' => $install?->device_model, 'screen' => $screen !== null ? mb_substr($screen, 0, 48) : null,
            'read' => false, 'created_at' => $now->format(self::FORMAT),
        ]);
    }

    /**
     * The panel's numbers over the last [$days] days: count, average rating, the spread of ratings, kinds, and the
     * average per week (is it getting better?).
     */
    public function stats(int $days = 90): array
    {
        $since = Carbon::now('UTC')->subDays($days)->format(self::FORMAT);
        $rows = DB::table('feedback')->where('created_at', '>=', $since)->get(['rating', 'category', 'created_at', 'trigger']);
        $rated = $rows->whereNotNull('rating');
        $weeks = [];
        foreach ($rated as $r) {
            $w = Carbon::parse((string) $r->created_at, 'UTC')->startOfWeek(Carbon::SATURDAY)->toDateString();
            $weeks[$w][] = (int) $r->rating;
        }
        ksort($weeks);

        return [
            'days' => $days, 'count' => $rows->count(), 'rated' => $rated->count(),
            'average' => $rated->isEmpty() ? null : round($rated->avg('rating'), 2),
            'ratings' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($n) => [$n => $rated->where('rating', $n)->count()])->all(),
            'categories' => collect(self::CATEGORIES)->map(fn ($l, $k) => $rows->where('category', $k)->count())->filter()->all(),
            'fromSurvey' => $rows->where('trigger', 'periodic')->count(),
            'unread' => DB::table('feedback')->where('read', false)->count(),
            'weekly' => array_map(fn ($w, $list) => ['week' => $w, 'count' => count($list), 'average' => round(array_sum($list) / count($list), 2)], array_keys($weeks), $weeks),
        ];
    }

    /** The newest answers, optionally of one kind, one rating or unread only. */
    public function list(?string $category, ?int $rating, bool $unreadOnly, int $page = 0, int $size = 50): array
    {
        $q = DB::table('feedback')->when($category, fn ($w) => $w->where('category', $category))
            ->when($rating, fn ($w) => $w->where('rating', $rating))->when($unreadOnly, fn ($w) => $w->where('read', false));
        $total = (clone $q)->count();
        $items = $q->orderByDesc('created_at')->orderByDesc('id')->offset(max(0, $page) * $size)->limit($size)->get();
        $users = DB::table('users')->whereIn('id', $items->pluck('user_id')->filter()->unique()->all())->get(['id', 'username', 'display_name'])->keyBy('id');

        return ['total' => $total, 'page' => $page, 'size' => $size, 'items' => $items->map(fn ($f) => [
            'id' => (int) $f->id, 'installId' => $f->install_id, 'userId' => $f->user_id,
            'user' => $f->user_id && $users->has($f->user_id) ? ($users[$f->user_id]->display_name ?: $users[$f->user_id]->username) : null,
            'rating' => $f->rating === null ? null : (int) $f->rating, 'category' => $f->category, 'message' => $f->message,
            'trigger' => $f->trigger, 'appVersion' => $f->app_version, 'deviceModel' => $f->device_model, 'screen' => $f->screen,
            'read' => (bool) $f->read, 'createdAt' => Carbon::parse((string) $f->created_at, 'UTC')->getTimestampMs(),
        ])->all()];
    }

    public function markAllRead(): int
    {
        return DB::table('feedback')->where('read', false)->update(['read' => true]);
    }
}
