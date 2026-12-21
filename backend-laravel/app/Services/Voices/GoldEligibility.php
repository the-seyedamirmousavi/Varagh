<?php

namespace App\Services\Voices;

use App\Models\VoiceWork;
use App\Support\Fa;
use App\Support\LocalTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a creator needs before a recording can be for gold members only (config varagh.voices.gold, changed from the
 * panel's «مدل درآمد» page): enough published audio, listeners in the last 30 days, a good rating over enough
 * reviews, some time since their first recording, and no open copyright report. Their first gold recording waits
 * for the admin when first_review is on (it plays for everyone meanwhile).
 */
class GoldEligibility
{
    /**
     * What this creator is missing, in words for the app (empty: nothing). [$work] is the recording being made gold;
     * its own audio counts towards the minutes.
     *
     * @return list<string>
     */
    public static function missing(string $creatorId, VoiceWork $work): array
    {
        $c = (array) config('varagh.voices.gold', []);
        $works = DB::table('voice_works')->where('creator_id', $creatorId)->where('status', 'PUBLISHED')
            ->selectRaw('coalesce(sum(duration_ms), 0) as ms, coalesce(sum(rating_sum), 0) as stars, coalesce(sum(rating_count), 0) as votes, min(published_at) as first')
            ->first();
        $out = [];
        $minutes = intdiv((int) $works->ms + ($work->status === 'PUBLISHED' ? 0 : (int) $work->duration_ms), 60_000);
        if (($need = (int) ($c['min_minutes'] ?? 0)) > 0 && $minutes < $need) {
            $out[] = 'دست‌کم '.Fa::num($need).' دقیقه صدای منتشرشده (الان '.Fa::num($minutes).')';
        }
        if (($need = (int) ($c['min_listeners'] ?? 0)) > 0) {
            $since = Carbon::now(LocalTime::zone())->subDays(30)->format('Y-m-d');
            $listeners = (int) DB::table('listening_minutes')->where('creator_id', $creatorId)->where('target_type', 'VOICE')
                ->where('day', '>=', $since)->distinct()->count('reader');
            if ($listeners < $need) {
                $out[] = Fa::num($need).' شنونده در ۳۰ روز اخیر (الان '.Fa::num($listeners).')';
            }
        }
        $votes = (int) $works->votes;
        $rating = $votes > 0 ? (int) $works->stars / $votes : 0.0;
        $minRating = (float) ($c['min_rating'] ?? 0);
        $minVotes = (int) ($c['min_votes'] ?? 0);
        if (($minRating > 0 && $rating < $minRating) || ($minVotes > 0 && $votes < $minVotes)) {
            $out[] = 'امتیاز '.Fa::num($minRating, false).' از ۵ با دست‌کم '.Fa::num($minVotes).' رأی (الان '.Fa::num(round($rating, 1), false).' با '.Fa::num($votes).' رأی)';
        }
        if (($need = (int) ($c['min_age_days'] ?? 0)) > 0) {
            $days = $works->first === null ? 0 : (int) Carbon::parse($works->first, 'UTC')->diffInDays(Carbon::now());
            if ($days < $need) {
                $out[] = Fa::num($need).' روز از اولین انتشار (الان '.Fa::num($days).' روز)';
            }
        }
        if ((bool) ($c['no_copyright_reports'] ?? false)) {
            $reported = DB::table('content_reports')->where('target_type', 'WORK')->where('reason', 'COPYRIGHT')->where('status', 'OPEN')
                ->whereIn('target_id', DB::table('voice_works')->where('creator_id', $creatorId)->select('id'))->exists();
            if ($reported) {
                $out[] = 'بدون شکایت باز حق نشر';
            }
        }

        return $out;
    }

    /** The admin reviews this creator's first gold recording: none of their other recordings is gold and accepted yet. */
    public static function needsReview(string $creatorId, VoiceWork $work): bool
    {
        if (! (bool) config('varagh.voices.gold.first_review', false)) {
            return false;
        }

        return ! DB::table('voice_works')->where('creator_id', $creatorId)->where('id', '!=', $work->id ?? '')->where('access', 'GOLD')
            ->where(fn ($q) => $q->whereNull('gold_status')->orWhere('gold_status', 'APPROVED'))->exists();
    }
}
