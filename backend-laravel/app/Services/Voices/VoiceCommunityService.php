<?php

namespace App\Services\Voices;

use App\Models\ContentReport;
use App\Models\User;
use App\Models\VoiceComment;
use App\Models\VoiceWork;
use App\Services\AuditService;
use App\Support\ApiException;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Listeners talking to creators: reviews (stars and a few words, one per listener), replies and reports. Works are published at once, so reports are the safety net: enough open reports hide a work or a comment
 * until an admin looks (config varagh.voices.hide_after_reports).
 */
class VoiceCommunityService
{
    public const REASONS = ['COPYRIGHT', 'INAPPROPRIATE', 'SPAM', 'OTHER'];

    public function __construct(
        private readonly VoiceService $voices,
        private readonly AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- reviews and comments

    /** Reviews first (newest first), each with its replies; hidden ones only for their writer. */
    public function comments(string $workId, ?string $viewer, int $limit = 50): array
    {
        $work = $this->voices->visible($workId, $viewer);
        $rows = VoiceComment::where('work_id', $work->id)
            ->where(fn ($q) => $q->where('hidden', false)->when($viewer !== null, fn ($w) => $w->orWhere('user_id', $viewer)))
            ->orderByDesc('created_at')->limit(500)->get();
        $users = User::whereIn('id', $rows->pluck('user_id')->unique())->get()->keyBy('id');
        $present = fn (VoiceComment $c) => Util::compact([
            'id' => $c->id, 'body' => $c->body, 'stars' => $c->stars, 'createdAt' => Util::ms($c->created_at),
            'author' => ($u = $users->get($c->user_id)) ? $this->voices->creatorCard($u) : null,
            'byCreator' => $c->user_id === $work->creator_id, 'mine' => $c->user_id === $viewer, 'hidden' => $c->hidden ?: null,
        ]);
        $replies = $rows->whereNotNull('parent_id')->groupBy('parent_id');

        return $rows->whereNull('parent_id')->take(min(200, $limit))->values()->map(fn (VoiceComment $c) => $present($c) + [
            'replies' => ($replies->get($c->id) ?? collect())->sortBy('created_at')->values()->map($present)->all(),
        ])->all();
    }

    /**
     * A review ([$stars] 1-5, replacing the listener's earlier one) or a reply ([$parentId]). Reviews need the listener to
     * have access (free, or gold for a gold work); the creator may only reply.
     */
    public function comment(string $userId, string $workId, string $body, ?int $stars, ?string $parentId): array
    {
        $work = $this->voices->visible($workId, $userId);
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) {
            throw ApiException::invalid('INVALID_BODY', 'A comment of up to 1000 characters');
        }
        if ($parentId !== null) {
            $parent = Str::isUuid($parentId) ? VoiceComment::where('work_id', $work->id)->whereKey($parentId)->whereNull('parent_id')->where('hidden', false)->first() : null;
            if ($parent === null) {
                throw ApiException::notFound('COMMENT_NOT_FOUND', 'Not found');
            }
            $stars = null;
        } elseif ($stars !== null) {
            if ($stars < 1 || $stars > 5) {
                throw ApiException::invalid('INVALID_STARS', 'Stars from 1 to 5');
            }
            if ($work->creator_id === $userId) {
                throw ApiException::forbidden('OWN_WORK', 'Creators do not rate their own work');
            }
            if (! $this->voices->canListen($work, $userId)) {
                throw ApiException::forbidden('GOLD_ONLY', 'This recording is for gold members');
            }
        }
        $comment = DB::transaction(function () use ($work, $userId, $body, $stars, $parentId) {
            $existing = $stars === null ? null : VoiceComment::where('work_id', $work->id)->where('user_id', $userId)->whereNull('parent_id')->whereNotNull('stars')->first();
            if ($existing !== null) {
                $old = (int) $existing->stars;
                $existing->update(['body' => $body, 'stars' => $stars]);
                VoiceWork::whereKey($work->id)->update(['rating_sum' => DB::raw('rating_sum + '.($stars - $old))]);

                return $existing;
            }
            $c = VoiceComment::create(['work_id' => $work->id, 'user_id' => $userId, 'parent_id' => $parentId, 'stars' => $stars, 'body' => $body, 'hidden' => false]);
            $updates = ['comment_count' => DB::raw('comment_count + 1')];
            if ($stars !== null) {
                $updates += ['rating_count' => DB::raw('rating_count + 1'), 'rating_sum' => DB::raw('rating_sum + '.(int) $stars)];
            }
            VoiceWork::whereKey($work->id)->update($updates);

            return $c;
        });
        $activity = app(CreatorActivityService::class);
        if ($parentId === null) {
            $activity->notify($work->creator_id, $stars !== null ? 'REVIEW' : 'COMMENT', $work->id, $userId, $body);
        } else {
            $parentAuthor = VoiceComment::whereKey($parentId)->value('user_id');
            if ($parentAuthor !== null) {
                $activity->notify($parentAuthor, 'REPLY', $work->id, $userId, $body);
            }
            if ($parentAuthor !== $work->creator_id) {
                $activity->notify($work->creator_id, 'COMMENT', $work->id, $userId, $body);
            }
        }

        return ['id' => $comment->id];
    }

    public function deleteComment(string $userId, string $commentId): void
    {
        $c = Str::isUuid($commentId) ? VoiceComment::find($commentId) : null;
        $work = $c === null ? null : VoiceWork::find($c->work_id);
        // the writer, or the creator on their own work
        if ($c === null || $work === null || ($c->user_id !== $userId && $work->creator_id !== $userId)) {
            throw ApiException::notFound('COMMENT_NOT_FOUND', 'Not found');
        }
        DB::transaction(function () use ($c) {
            $removed = VoiceComment::where('parent_id', $c->id)->count() + 1;
            $updates = ['comment_count' => DB::raw("case when comment_count > {$removed} then comment_count - {$removed} else 0 end")];
            if ($c->stars !== null) {
                $updates += ['rating_count' => DB::raw('rating_count - 1'), 'rating_sum' => DB::raw('rating_sum - '.(int) $c->stars)];
            }
            VoiceComment::where('parent_id', $c->id)->delete();
            $c->delete();
            VoiceWork::whereKey($c->work_id)->update($updates);
        });
    }

    // ---------------------------------------------------------------- reports

    /** Reports a work or a comment, once per reader. Enough open reports hide it until an admin decides. */
    public function report(string $userId, string $targetType, string $targetId, string $reason, ?string $details): void
    {
        $targetType = strtoupper($targetType);
        $reason = strtoupper($reason);
        if (! in_array($reason, self::REASONS, true)) {
            throw ApiException::invalid('INVALID_REASON', 'reason must be COPYRIGHT, INAPPROPRIATE, SPAM or OTHER');
        }
        $target = match ($targetType) {
            'WORK' => Str::isUuid($targetId) ? VoiceWork::find($targetId) : null,
            'COMMENT' => Str::isUuid($targetId) ? VoiceComment::find($targetId) : null,
            default => throw ApiException::invalid('INVALID_TARGET', 'targetType must be WORK or COMMENT'),
        };
        if ($target === null) {
            throw ApiException::notFound('NOT_FOUND', 'Not found');
        }
        $owner = $targetType === 'WORK' ? $target->creator_id : $target->user_id;
        if ($owner === $userId) {
            throw ApiException::invalid('OWN_CONTENT', 'You cannot report your own content');
        }
        DB::transaction(function () use ($userId, $targetType, $target, $reason, $details) {
            $inserted = ContentReport::query()->insertOrIgnore([
                'id' => (string) Str::uuid(), 'target_type' => $targetType, 'target_id' => $target->id, 'reporter_id' => $userId,
                'reason' => $reason, 'details' => $details === null ? null : mb_substr(trim($details), 0, 500), 'status' => 'OPEN',
                'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            ]);
            if ($inserted === 0) {
                return; // already reported by this reader
            }
            $open = ContentReport::where('target_type', $targetType)->where('target_id', $target->id)->where('status', 'OPEN')->count();
            $threshold = (int) config('varagh.voices.hide_after_reports');
            if ($targetType === 'WORK') {
                $target->open_reports = $open;
                if ($open >= $threshold && $target->status === 'PUBLISHED') {
                    $target->status = 'HIDDEN';
                    $target->hidden_reason = 'REPORTS';
                }
            } else {
                $target->open_reports = $open;
                $target->hidden = $target->hidden || $open >= $threshold;
            }
            $target->save();
        });
    }

    /** The admin's decision on everything reported about a target: uphold (remove) or dismiss (restore). */
    public function decide(string $adminId, string $targetType, string $targetId, bool $uphold): void
    {
        DB::transaction(function () use ($adminId, $targetType, $targetId, $uphold) {
            ContentReport::where('target_type', $targetType)->where('target_id', $targetId)->where('status', 'OPEN')
                ->update(['status' => $uphold ? 'UPHELD' : 'DISMISSED', 'decided_by' => $adminId, 'decided_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
            if ($targetType === 'WORK' && ($w = VoiceWork::find($targetId))) {
                $w->open_reports = 0;
                if ($uphold) {
                    $w->status = 'REMOVED';
                    $w->hidden_reason = 'ADMIN';
                } elseif ($w->status === 'HIDDEN' && $w->hidden_reason === 'REPORTS') {
                    $w->status = 'PUBLISHED';
                    $w->hidden_reason = null;
                }
                $w->save();
            } elseif ($targetType === 'COMMENT' && ($c = VoiceComment::find($targetId))) {
                $c->update(['open_reports' => 0, 'hidden' => $uphold]);
            }
            $this->audit->admin($adminId, $uphold ? 'REPORT_UPHELD' : 'REPORT_DISMISSED', $targetType, $targetId);
        });
    }

    /** Open reports grouped by what they are about, most reported first. */
    public function openReports(int $limit = 100): array
    {
        $groups = ContentReport::where('status', 'OPEN')->get()->groupBy(fn ($r) => $r->target_type.':'.$r->target_id);
        $out = [];
        foreach ($groups as $rows) {
            $first = $rows->first();
            $target = $first->target_type === 'WORK' ? VoiceWork::find($first->target_id) : VoiceComment::find($first->target_id);
            if ($target === null) {
                continue;
            }
            $out[] = [
                'targetType' => $first->target_type, 'targetId' => $first->target_id, 'count' => $rows->count(),
                'reasons' => $rows->countBy('reason')->all(), 'details' => $rows->pluck('details')->filter()->take(5)->values()->all(),
                'title' => $first->target_type === 'WORK' ? $target->title : mb_substr($target->body, 0, 140),
                'workId' => $first->target_type === 'WORK' ? $target->id : $target->work_id,
                'hidden' => $first->target_type === 'WORK' ? $target->status !== 'PUBLISHED' : (bool) $target->hidden,
                'lastAt' => $rows->max('created_at'),
            ];
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_slice($out, 0, $limit);
    }
}
