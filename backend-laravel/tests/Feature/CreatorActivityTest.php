<?php

namespace Tests\Feature;

use App\Services\Voices\CreatorActivityService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Session;
use Tests\TestCase;

/** Likes, and everything that tells a creator their recordings are heard: activity, milestones, notifications, stats. */
class CreatorActivityTest extends TestCase
{
    private function published(Session $creator, string $title = 'شب‌های روشن'): string
    {
        $this->businessOn($creator);
        $work = $this->postJson('/v1/voices', ['title' => $title, 'category' => 'story', 'language' => 'fa', 'rights' => 'PUBLIC_DOMAIN'], $this->h($creator))->assertCreated()->json('id');
        $this->post("/v1/voices/{$work}/chapters", ['title' => 'فصل ۱', 'durationMs' => 60_000, 'file' => self::file('ch.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertCreated();
        $this->postJson("/v1/voices/{$work}/publish", ['rightsConfirmed' => true], $this->h($creator))->assertOk();

        return $work;
    }

    /** The creator's phone, so their notifications have somewhere to go. */
    private function phoneOf(Session $s): string
    {
        $install = (string) Str::uuid();
        $this->getJson('/v1/me', $this->h($s, ['X-Install-Id' => $install]));
        DB::table('analytics_installs')->where('install_id', $install)->update(['user_id' => $s->userId]);

        return $install;
    }

    public function test_listeners_like_a_recording_and_the_creator_hears_about_it(): void
    {
        $creator = $this->register();
        $work = $this->published($creator);
        $fan = $this->register();
        $other = $this->register();

        $this->postJson("/v1/voices/$work/like", [], $this->h($fan))->assertOk()->assertJson(['liked' => true, 'likeCount' => 1]);
        $this->postJson("/v1/voices/$work/like", [], $this->h($fan))->assertOk()->assertJson(['likeCount' => 1]); // once per listener
        $this->postJson("/v1/voices/$work/like", [], $this->h($other))->assertOk()->assertJson(['likeCount' => 2]);
        $this->postJson("/v1/voices/$work/like", [], $this->h($creator))->assertForbidden()->assertJsonPath('code', 'OWN_WORK');
        $this->postJson("/v1/voices/$work/like")->assertUnauthorized();

        $this->getJson("/v1/voices/$work", $this->h($fan))->assertJsonPath('likeCount', 2)->assertJsonPath('likedByMe', true);
        $this->getJson("/v1/voices/$work", $this->h($creator))->assertJsonPath('likedByMe', false);

        $this->deleteJson("/v1/voices/$work/like", [], $this->h($other))->assertOk()->assertJson(['liked' => false, 'likeCount' => 1]);
        $activity = $this->getJson('/v1/me/voice-activity', $this->h($creator))->assertOk()->json();
        $this->assertSame(1, $activity['unread'], 'a like taken back before it was seen is not news');
        $this->assertSame('LIKE', $activity['items'][0]['kind']);
        $this->assertSame($work, $activity['items'][0]['work']['id']);
        $this->assertSame($fan->userId, $activity['items'][0]['actor']['id']);

        // a review, a comment and the creator's reply
        $this->postJson("/v1/voices/$work/comments", ['body' => 'صدای گرمی دارید', 'stars' => 5], $this->h($fan))->assertCreated();
        $comment = $this->postJson("/v1/voices/$work/comments", ['body' => 'فصل بعد کی می‌آید؟'], $this->h($other))->assertCreated()->json('id');
        $this->postJson("/v1/voices/$work/comments", ['body' => 'هفتهٔ بعد!', 'parentId' => $comment], $this->h($creator))->assertCreated();
        $kinds = array_column($this->getJson('/v1/me/voice-activity', $this->h($creator))->json('items'), 'kind');
        $this->assertSame(['COMMENT', 'REVIEW', 'LIKE'], $kinds, 'the creator\'s own reply is not news to them');
        $this->assertSame(['REPLY'], array_column($this->getJson('/v1/me/voice-activity', $this->h($other))->json('items'), 'kind'));

        $one = $activity['items'][0]['id'];
        $this->postJson('/v1/me/voice-activity/read?id='.$one, [], $this->h($other))->assertNoContent();
        $this->assertSame(3, $this->getJson('/v1/me/voice-activity', $this->h($creator))->json('unread'));
        $this->postJson('/v1/me/voice-activity/read?id='.$one, [], $this->h($creator))->assertNoContent();
        $this->assertSame(2, $this->getJson('/v1/me/voice-activity', $this->h($creator))->json('unread'));
        $this->postJson('/v1/me/voice-activity/read', [], $this->h($creator))->assertNoContent();
        $this->assertSame(0, $this->getJson('/v1/me/voice-activity', $this->h($creator))->json('unread'));
    }

    public function test_the_creator_gets_one_gathered_notification_and_milestones_are_celebrated(): void
    {
        $creator = $this->register();
        $phone = $this->phoneOf($creator);
        $work = $this->published($creator, 'قصه‌های شب');
        $fans = [];
        for ($i = 0; $i < 10; $i++) {
            $fans[] = $f = $this->register();
            $this->postJson("/v1/voices/$work/like", [], $this->h($f))->assertOk();
        }
        $this->postJson("/v1/voices/$work/comments", ['body' => 'عالی بود'], $this->h($fans[0]))->assertCreated();

        $this->assertSame(1, app(CreatorActivityService::class)->pushDigests());
        $messages = $this->getJson('/v1/inbox', ['X-Install-Id' => $phone])->json('messages');
        $this->assertCount(1, $messages, 'eleven events, one notification');
        $this->assertStringContainsString('۱۰ پسند', $messages[0]['title']); // the 10th like is a milestone
        $this->assertStringContainsString('۱۰ نفر پسندیدند', $messages[0]['body']);
        $this->assertStringContainsString('۱ نظر تازه', $messages[0]['body']);
        $this->assertSame($work, $messages[0]['voiceId']);

        // more news soon after: it waits for the next digest
        $this->postJson("/v1/voices/$work/comments", ['body' => 'باز هم!'], $this->h($fans[1]))->assertCreated();
        $this->assertSame(0, app(CreatorActivityService::class)->pushDigests());
        Carbon::setTestNow(Carbon::now()->addHours(CreatorActivityService::DIGEST_HOURS + 1));
        $this->assertSame(1, app(CreatorActivityService::class)->pushDigests());
        $this->assertStringContainsString('شنیده می‌شود', $this->getJson('/v1/inbox', ['X-Install-Id' => $phone])->json('messages.0.title'));
    }

    public function test_creators_see_how_they_are_doing_and_the_week_s_top_voices(): void
    {
        $creator = $this->register();
        $work = $this->published($creator);
        $quiet = $this->register();
        $this->published($quiet, 'آرام');
        $listener = $this->register();
        $this->postJson("/v1/voices/$work/listen", ['positionMs' => 30_000, 'listenedMs' => 120_000], $this->h($listener))->assertNoContent();
        $this->postJson("/v1/voices/$work/like", [], $this->h($listener))->assertOk();
        $this->postJson("/v1/voices/$work/comments", ['body' => 'خوب بود'], $this->h($listener))->assertCreated();

        $stats = $this->getJson('/v1/me/creator-stats', $this->h($creator))->assertOk()->json();
        $this->assertSame([1, 1, 1, 1], [$stats['works'], $stats['listeners'], $stats['likes'], $stats['comments']]);
        $this->assertSame(['listeners' => 1, 'likes' => 1, 'comments' => 1], $stats['thisWeek']);
        $this->assertSame(['listeners' => 0, 'likes' => 0, 'comments' => 0], $stats['lastWeek']);
        $this->assertSame($work, $stats['bestThisWeek']['id']);
        $this->assertSame(1, $stats['bestThisWeek']['likeCount']);

        $weekly = $this->getJson('/v1/explore', $this->h($listener))->assertOk()->json('weeklyCreators');
        $this->assertSame($creator->userId, $weekly[0]['id']);
        $this->assertSame([1, 1, 1], [$weekly[0]['weekListeners'], $weekly[0]['weekLikes'], $weekly[0]['weekComments']]);
        $this->assertNotContains($quiet->userId, array_column($weekly, 'id'));
    }
}
