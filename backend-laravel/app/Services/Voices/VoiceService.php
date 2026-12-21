<?php

namespace App\Services\Voices;

use App\Models\User;
use App\Models\VoiceCategory;
use App\Models\VoiceChapter;
use App\Models\VoiceListen;
use App\Models\VoiceWork;
use App\Services\AuditService;
use App\Services\Commerce\PremiumService;
use App\Support\CurrentInstall;
use App\Services\Media\ContentSniffer;
use App\Services\Storage\StorageService;
use App\Services\Storage\TooLargeException;
use App\Support\ApiException;
use App\Support\Languages;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «صداها»: audiobooks readers record in the app. The creator builds a draft (details, cover, chapters recorded on the
 * phone and uploaded one at a time), then publishes it at once. A work is FREE for everyone or GOLD for gold members;
 * the minutes gold members listen are what the creator is paid for (see AccountingService).
 */
class VoiceService
{
    public const RIGHTS = ['OWN', 'PUBLIC_DOMAIN', 'PERMISSION'];

    public function __construct(
        private readonly StorageService $storage,
        private readonly PremiumService $premium,
        private readonly AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- categories

    public function categories(): array
    {
        $en = \App\Support\Region::current()['language'] === 'en';

        return VoiceCategory::orderBy('sort')->get()->map(fn (VoiceCategory $c) => [
            'slug' => $c->slug, 'name' => $en ? $c->name_en : $c->name_fa, 'nameFa' => $c->name_fa, 'nameEn' => $c->name_en, 'emoji' => $c->emoji,
        ])->all();
    }

    // ---------------------------------------------------------------- the creator's side

    public function create(string $userId, array $in): VoiceWork
    {
        if (! app(\App\Services\Business\BusinessService::class)->isEnabled($userId)) {
            throw ApiException::forbidden('BUSINESS_REQUIRED', 'Turn on business mode in settings to record');
        }
        $work = new VoiceWork(['creator_id' => $userId, 'status' => 'DRAFT', 'access' => 'FREE', 'rights' => 'OWN', 'language' => 'fa', 'category' => 'other']);
        $this->fill($work, $in, creating: true);
        $work->save();
        $this->audit->user($userId, 'VOICE_CREATED', 'VoiceWork', $work->id, $work->title);

        return $work;
    }

    public function update(string $userId, string $workId, array $in): VoiceWork
    {
        $work = $this->own($userId, $workId);
        $this->fill($work, $in, creating: false);
        $work->save();

        return $work;
    }

    private function fill(VoiceWork $work, array $in, bool $creating): void
    {
        if ($creating || array_key_exists('title', $in)) {
            $title = trim((string) ($in['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 120) {
                throw ApiException::invalid('INVALID_TITLE', 'A title of up to 120 characters');
            }
            $work->title = $title;
        }
        if (array_key_exists('description', $in)) {
            $d = trim((string) $in['description']);
            if (mb_strlen($d) > 4000) {
                throw ApiException::invalid('INVALID_DESCRIPTION', 'At most 4000 characters');
            }
            $work->description = $d === '' ? null : $d;
        }
        if (array_key_exists('category', $in)) {
            if (! VoiceCategory::whereKey((string) $in['category'])->exists()) {
                throw ApiException::invalid('INVALID_CATEGORY', 'Unknown category');
            }
            $work->category = (string) $in['category'];
        }
        if (array_key_exists('language', $in)) {
            $work->language = Languages::normalize((string) $in['language']) ?? throw ApiException::invalid('INVALID_LANGUAGE', 'A language code such as fa or en');
        }
        if (array_key_exists('access', $in)) {
            $access = strtoupper((string) $in['access']);
            if (! in_array($access, ['FREE', 'GOLD'], true)) {
                throw ApiException::invalid('INVALID_ACCESS', 'access must be FREE or GOLD');
            }
            if ($access === 'GOLD' && $work->access !== 'GOLD') {
                // gold-only needs a creator who has earned it (the panel's «مدل درآمد» page sets the conditions)
                $missing = GoldEligibility::missing($work->creator_id, $work);
                if ($missing !== []) {
                    throw ApiException::forbidden('GOLD_NOT_ELIGIBLE', 'برای طلایی کردن هنوز لازم است: '.implode('، ', $missing));
                }
                $work->gold_status = GoldEligibility::needsReview($work->creator_id, $work) ? 'PENDING' : null;
            } elseif ($access === 'FREE') {
                $work->gold_status = null;
            }
            $work->access = $access;
        }
        if (array_key_exists('rights', $in)) {
            $rights = strtoupper((string) $in['rights']);
            if (! in_array($rights, self::RIGHTS, true)) {
                throw ApiException::invalid('INVALID_RIGHTS', 'rights must be OWN, PUBLIC_DOMAIN or PERMISSION');
            }
            $work->rights = $rights;
        }
        if (array_key_exists('rightsNote', $in)) {
            $work->rights_note = ($n = trim((string) $in['rightsNote'])) === '' ? null : mb_substr($n, 0, 300);
        }
    }

    public function uploadCover(string $userId, string $workId, ?UploadedFile $file): VoiceWork
    {
        $work = $this->own($userId, $workId);
        $staged = $this->stage($file, (int) config('varagh.storage.max_cover_bytes'));
        if (! in_array(ContentSniffer::sniff($staged['head']), ContentSniffer::IMAGE, true)) {
            $this->storage->discard($staged);
            throw ApiException::invalid('INVALID_FILE_TYPE', 'The cover must be a JPEG, PNG or WebP image');
        }
        $old = $work->cover_key;
        $work->cover_key = $this->storage->commit($staged, 'voice');
        $work->cover_version++;
        $work->save();
        if ($old !== null) {
            $this->storage->delete($old);
        }

        return $work;
    }

    /** Adds a recorded chapter at the end (or at [$position], 1-based). */
    public function addChapter(string $userId, string $workId, ?UploadedFile $file, string $title, int $durationMs, ?int $position = null): VoiceChapter
    {
        $work = $this->own($userId, $workId);
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 120) {
            throw ApiException::invalid('INVALID_TITLE', 'A chapter title of up to 120 characters');
        }
        if ($durationMs < 1000 || $durationMs > 6 * 3600 * 1000) {
            throw ApiException::invalid('INVALID_DURATION', 'A chapter is between one second and six hours');
        }
        if ($work->chapter_count >= (int) config('varagh.voices.max_chapters')) {
            throw ApiException::invalid('TOO_MANY_CHAPTERS', 'At most '.config('varagh.voices.max_chapters').' chapters');
        }
        $staged = $this->stage($file, (int) config('varagh.voices.max_chapter_bytes'));
        $type = ContentSniffer::sniff($staged['head']);
        if (! in_array($type, ContentSniffer::AUDIO, true)) {
            $this->storage->discard($staged);
            throw ApiException::invalid('INVALID_FILE_TYPE', 'The chapter must be an audio file (M4A/AAC, MP3, OGG, WAV)');
        }
        $key = $this->storage->commit($staged, 'voice');
        try {
            return DB::transaction(function () use ($work, $title, $durationMs, $position, $key, $staged, $type) {
                $count = VoiceChapter::where('work_id', $work->id)->count();
                $at = $position === null ? $count + 1 : max(1, min($count + 1, $position));
                VoiceChapter::where('work_id', $work->id)->where('position', '>=', $at)->increment('position');
                $chapter = VoiceChapter::create([
                    'work_id' => $work->id, 'position' => $at, 'title' => $title, 'storage_key' => $key,
                    'content_type' => ContentSniffer::MIME[$type], 'size_bytes' => $staged['sizeBytes'], 'duration_ms' => $durationMs, 'sha256' => $staged['sha256'],
                ]);
                $this->recount($work);

                return $chapter;
            });
        } catch (Throwable $e) {
            $this->storage->delete($key);
            throw $e;
        }
    }

    public function renameChapter(string $userId, string $workId, string $chapterId, string $title): void
    {
        $work = $this->own($userId, $workId);
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 120) {
            throw ApiException::invalid('INVALID_TITLE', 'A chapter title of up to 120 characters');
        }
        $chapter = VoiceChapter::where('work_id', $work->id)->whereKey($chapterId)->first() ?? throw ApiException::notFound('CHAPTER_NOT_FOUND', 'Not found');
        $chapter->update(['title' => $title]);
    }

    /** @param  list<string>  $chapterIds  every chapter, in the new order */
    public function reorderChapters(string $userId, string $workId, array $chapterIds): void
    {
        $work = $this->own($userId, $workId);
        $current = VoiceChapter::where('work_id', $work->id)->pluck('id')->all();
        if (count($chapterIds) !== count($current) || array_diff($current, $chapterIds) !== []) {
            throw ApiException::invalid('INVALID_ORDER', 'Send every chapter id exactly once');
        }
        DB::transaction(function () use ($chapterIds) {
            foreach (array_values($chapterIds) as $i => $id) {
                VoiceChapter::whereKey($id)->update(['position' => $i + 1]);
            }
        });
    }

    public function deleteChapter(string $userId, string $workId, string $chapterId): void
    {
        $work = $this->own($userId, $workId);
        $chapter = VoiceChapter::where('work_id', $work->id)->whereKey($chapterId)->first() ?? throw ApiException::notFound('CHAPTER_NOT_FOUND', 'Not found');
        if ($work->isPublished() && $work->chapter_count <= 1) {
            throw ApiException::conflict('LAST_CHAPTER', 'A published work keeps at least one chapter; unpublish it first');
        }
        DB::transaction(function () use ($work, $chapter) {
            $chapter->delete();
            VoiceChapter::where('work_id', $work->id)->where('position', '>', $chapter->position)->decrement('position');
            $this->recount($work);
        });
        $this->storage->delete($chapter->storage_key);
    }

    private function recount(VoiceWork $work): void
    {
        $work->chapter_count = VoiceChapter::where('work_id', $work->id)->count();
        $work->duration_ms = (int) VoiceChapter::where('work_id', $work->id)->sum('duration_ms');
        $work->save();
    }

    /** Publishes at once; the creator is not asked about rights (older apps still send rightsConfirmed, it is ignored). */
    public function publish(string $userId, string $workId): VoiceWork
    {
        [$work, $firstPublication] = DB::transaction(function () use ($userId, $workId) {
            VoiceWork::whereKey($workId)->lockForUpdate()->first();
            $work = $this->own($userId, $workId);
            if ($work->status === 'REMOVED') {
                throw ApiException::forbidden('WORK_REMOVED', 'This work was removed after reports');
            }
            if ($work->chapter_count < 1) {
                throw ApiException::conflict('NO_CHAPTERS', 'Record at least one chapter first');
            }
            if ($work->status === 'HIDDEN' && $work->open_reports >= (int) config('varagh.voices.hide_after_reports')) {
                throw ApiException::forbidden('UNDER_REVIEW', 'This work is hidden while reports are reviewed');
            }
            $work->status = 'PUBLISHED';
            $work->hidden_reason = null;
            $firstPublication = $work->published_at === null;
            $work->published_at ??= Carbon::now();
            $work->save();
            User::whereKey($userId)->update(['is_public' => true]);
            $this->audit->user($userId, 'VOICE_PUBLISHED', 'VoiceWork', $work->id, "rights={$work->rights} access={$work->access}");

            return [$work, $firstPublication];
        });

        if ($firstPublication) {
            $creator = User::find($userId);
            $name = $creator === null ? '' : $this->creatorCard($creator)['displayName'];
            $push = app(\App\Services\Notifications\PushService::class);
            foreach (DB::table('follows')->where('followee_id', $userId)->pluck('follower_id') as $follower) {
                try {
                    $push->sendToUser($follower, 'صدای تازه از '.$name, $work->title, $work->id);
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }

        return $work;
    }

    public function unpublish(string $userId, string $workId): VoiceWork
    {
        $work = $this->own($userId, $workId);
        if ($work->status === 'PUBLISHED') {
            $work->update(['status' => 'HIDDEN', 'hidden_reason' => 'CREATOR']);
        }

        return $work;
    }

    /** Deletes a work and its recordings (the minutes already listened stay in the accounts). */
    public function delete(string $userId, string $workId): void
    {
        $work = $this->own($userId, $workId);
        $keys = VoiceChapter::where('work_id', $work->id)->pluck('storage_key')->all();
        if ($work->cover_key !== null) {
            $keys[] = $work->cover_key;
        }
        $work->delete();
        foreach ($keys as $key) {
            $this->storage->delete($key);
        }
    }

    /** The creator's own works, drafts included, in the order of their page. */
    public function mine(string $userId): array
    {
        return self::pageOrder(VoiceWork::where('creator_id', $userId))->get()
            ->map(fn (VoiceWork $w) => $this->summary($w, withStatus: true))->all();
    }

    /** A creator's page: the order they chose, then anything not placed yet, newest first. */
    public static function pageOrder($query)
    {
        return $query->orderByRaw('case when page_position is null then 1 else 0 end')->orderBy('page_position')
            ->orderByDesc('published_at')->orderByDesc('updated_at');
    }

    /** The creator puts their recordings in the order of [$workIds] (every one of their works, once). */
    public function reorderWorks(string $userId, array $workIds): void
    {
        $current = VoiceWork::where('creator_id', $userId)->pluck('id')->all();
        $workIds = array_values(array_map('strval', $workIds));
        if (count($workIds) !== count($current) || array_diff($current, $workIds) !== [] || count(array_unique($workIds)) !== count($workIds)) {
            throw ApiException::invalid('INVALID_ORDER', 'Send every one of your recordings exactly once');
        }
        DB::transaction(function () use ($userId, $workIds) {
            foreach ($workIds as $i => $id) {
                VoiceWork::whereKey($id)->where('creator_id', $userId)->update(['page_position' => $i + 1]);
            }
        });
    }

    private function own(string $userId, string $workId): VoiceWork
    {
        $work = Str::isUuid($workId) ? VoiceWork::find($workId) : null;
        if ($work === null || $work->creator_id !== $userId) {
            throw ApiException::notFound('WORK_NOT_FOUND', 'Not found');
        }

        return $work;
    }

    private function stage(?UploadedFile $file, int $maxBytes): array
    {
        if ($file === null || ! $file->isValid() || $file->getSize() === 0) {
            throw ApiException::invalid('EMPTY_FILE', 'No file uploaded');
        }
        try {
            return $this->storage->stage($file->getRealPath(), $maxBytes);
        } catch (TooLargeException) {
            throw new ApiException(413, 'FILE_TOO_LARGE', 'The file exceeds '.intdiv($maxBytes, 1024 * 1024).' MB');
        }
    }

    // ---------------------------------------------------------------- the listener's side

    /** A work anyone may see: published, or the viewer's own. */
    public function visible(string $workId, ?string $viewer): VoiceWork
    {
        $work = Str::isUuid($workId) ? VoiceWork::find($workId) : null;
        $ok = $work !== null && ($work->isPublished() || $work->creator_id === $viewer);
        if (! $ok) {
            throw ApiException::notFound('WORK_NOT_FOUND', 'Not found');
        }

        return $work;
    }

    /** Free works for everyone; gold works for gold members and their creator. */
    public function canListen(VoiceWork $work, ?string $viewer): bool
    {
        return $work->isFree() || ($viewer !== null && $work->creator_id === $viewer) || $this->premium->isActive(CurrentInstall::id(), $viewer);
    }

    /** The work's page: details, creator, chapters (stream addresses for whoever may listen), and the viewer's state. */
    public function detail(string $workId, ?string $viewer): array
    {
        $work = $this->visible($workId, $viewer);
        $canListen = $this->canListen($work, $viewer);
        $listen = $viewer === null ? null : VoiceListen::where('work_id', $work->id)->where('user_id', $viewer)->first();
        $chapters = VoiceChapter::where('work_id', $work->id)->orderBy('position')->get()->map(fn (VoiceChapter $c) => Util::compact([
            'id' => $c->id, 'position' => $c->position, 'title' => $c->title, 'durationMs' => $c->duration_ms,
            'streamUrl' => $canListen ? PublicUrls::api("/voices/{$work->id}/chapters/{$c->id}/stream") : null,
        ]))->all();
        $myReview = $viewer === null ? null : \App\Models\VoiceComment::where('work_id', $work->id)->where('user_id', $viewer)->whereNull('parent_id')->whereNotNull('stars')->value('stars');

        return $this->summary($work, withStatus: $work->creator_id === $viewer) + Util::compact([
            'description' => $work->description,
            'rights' => $work->rights,
            'rightsNote' => $work->rights_note,
            'chapters' => $chapters,
            'canListen' => $canListen,
            'mine' => $work->creator_id === $viewer,
            'progress' => $listen === null ? null : Util::compact(['chapterId' => $listen->chapter_id, 'positionMs' => $listen->position_ms, 'completed' => $listen->completed]),
            'myStars' => $myReview,
            'likeCount' => (int) ($work->like_count ?? 0),
            'likedByMe' => $viewer !== null && DB::table('voice_likes')->where('work_id', $work->id)->where('user_id', $viewer)->exists(),
            'completionRate' => $work->listeners > 0 ? round($work->completions / $work->listeners, 2) : null,
        ]);
    }

    /** What a list shows of a work. */
    public function summary(VoiceWork $w, bool $withStatus = false, ?User $creator = null): array
    {
        $creator ??= User::find($w->creator_id);

        return Util::compact([
            'id' => $w->id, 'title' => $w->title, 'category' => $w->category, 'language' => $w->language,
            'coverUrl' => $w->cover_key === null ? null : PublicUrls::api("/voices/{$w->id}/cover?v={$w->cover_version}"),
            'access' => $w->access ?? 'FREE', 'goldPending' => ($w->gold_status ?? null) === 'PENDING' ? true : null, 'chapterCount' => $w->chapter_count, 'durationMs' => $w->duration_ms,
            'listeners' => $w->listeners, 'rating' => $w->rating(), 'ratingCount' => $w->rating_count, 'commentCount' => $w->comment_count,
            'likeCount' => (int) ($w->like_count ?? 0),
            'publishedAt' => Util::ms($w->published_at),
            'creator' => $creator === null ? null : $this->creatorCard($creator),
            'status' => $withStatus ? $w->status : null,
            'hiddenReason' => $withStatus ? $w->hidden_reason : null,
        ]);
    }

    public function creatorCard(User $u): array
    {
        return Util::compact([
            'id' => $u->id, 'username' => $u->username,
            'displayName' => $u->publicDisplayName(($brand = (string) DB::table('business_profiles')->where('user_id', $u->id)->where('enabled', true)->value('brand_name')) !== ''
                ? $brand : null),
            'goldUntil' => $this->premium->publicGoldUntil($u->id),
            'avatarUrl' => $u->avatar_key !== null && $u->is_public ? PublicUrls::avatar($u->id) : null,
        ]);
    }

    /** The audio of a chapter, for whoever may listen. */
    public function chapterFile(string $workId, string $chapterId, ?string $viewer): array
    {
        $work = $this->visible($workId, $viewer);
        if (! $this->canListen($work, $viewer)) {
            throw $viewer === null ? ApiException::unauthorized('UNAUTHORIZED', 'Sign in to listen') : ApiException::forbidden('GOLD_ONLY', 'This recording is for gold members');
        }
        $c = VoiceChapter::where('work_id', $work->id)->whereKey($chapterId)->first() ?? throw ApiException::notFound('CHAPTER_NOT_FOUND', 'Not found');

        return ['path' => $this->storage->path($c->storage_key), 'contentType' => $c->content_type, 'sha256' => $c->sha256];
    }

    public function coverFile(string $workId): array
    {
        $work = Str::isUuid($workId) ? VoiceWork::find($workId) : null;
        if ($work === null || $work->cover_key === null || $work->status === 'REMOVED') {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }
        $path = $this->storage->path($work->cover_key);

        return ['path' => $path, 'contentType' => ContentSniffer::MIME[ContentSniffer::sniff((string) file_get_contents($path, false, null, 0, 64)) ?? 'JPEG'], 'sha256' => sha1($work->cover_key.$work->cover_version)];
    }

    /**
     * Where the listener is, and how much they listened since the last report ([$listenedMs], capped). The first
     * report makes them a listener of the work; finishing makes it a completion. Both feed the explore ranking.
     */
    public function recordListening(string $userId, string $workId, ?string $chapterId, int $positionMs, int $listenedMs, bool $completed): void
    {
        $work = $this->visible($workId, $userId);
        if (! $this->canListen($work, $userId)) {
            throw ApiException::forbidden('GOLD_ONLY', 'This recording is for gold members');
        }
        $listenedMs = max(0, min($listenedMs, 10 * 60 * 1000)); // one report covers at most ten minutes
        $minutes = 0;
        $newListener = false;
        DB::transaction(function () use ($work, $userId, $chapterId, $positionMs, $listenedMs, $completed, &$minutes, &$newListener) {
            $row = VoiceListen::where('work_id', $work->id)->where('user_id', $userId)->lockForUpdate()->first();
            $first = $row === null;
            $row ??= new VoiceListen(['work_id' => $work->id, 'user_id' => $userId, 'listened_ms' => 0, 'completed' => false]);
            $wasCompleted = (bool) $row->completed;
            $before = (int) $row->listened_ms;
            $row->fill(['chapter_id' => $chapterId, 'position_ms' => max(0, $positionMs), 'listened_ms' => $before + $listenedMs, 'completed' => $wasCompleted || $completed])->save();
            $minutes = intdiv($before + $listenedMs, 60_000) - intdiv($before, 60_000);
            if ($work->creator_id !== $userId) {
                $updates = ['listened_ms' => DB::raw('listened_ms + '.(int) $listenedMs)];
                if ($first) {
                    $updates['listeners'] = DB::raw('listeners + 1');
                }
                if ($completed && ! $wasCompleted) {
                    $updates['completions'] = DB::raw('completions + 1');
                }
                VoiceWork::whereKey($work->id)->update($updates);
            }
            $newListener = $first && $work->creator_id !== $userId;
        });
        app(\App\Services\Accounting\ListeningLedger::class)->record($userId, CurrentInstall::id(), 'LISTEN', 'VOICE', $work->id, $work->creator_id, ! $work->isFree(), $listenedMs);
        if ($newListener) {
            app(CreatorActivityService::class)->milestone($work, 'listeners', (int) VoiceWork::whereKey($work->id)->value('listeners'));
        }
    }
}
