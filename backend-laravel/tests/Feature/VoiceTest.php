<?php

namespace Tests\Feature;

use App\Services\Commerce\PremiumService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Session;
use Tests\TestCase;

/** «صداها»: a reader records an audiobook in chapters, makes it free or gold-only and publishes it; others listen, review and report. */
class VoiceTest extends TestCase
{
    private function draft(Session $creator, array $in = []): string
    {
        $this->businessOn($creator);

        return $this->postJson('/v1/voices', $in + ['title' => 'شب‌های روشن', 'category' => 'story', 'language' => 'fa', 'rights' => 'PUBLIC_DOMAIN'],
            $this->h($creator))->assertCreated()->json('id');
    }

    private function chapter(Session $creator, string $work, string $title, int $ms = 60_000): TestResponse
    {
        return $this->post("/v1/voices/{$work}/chapters", ['title' => $title, 'durationMs' => $ms, 'file' => self::file('ch.mp3', self::sampleMp3(4000))],
            $this->h($creator, ['Accept' => 'application/json']));
    }

    private function published(Session $creator, array $in = [], int $chapters = 2): string
    {
        $work = $this->draft($creator, $in);
        for ($i = 1; $i <= $chapters; $i++) {
            $this->chapter($creator, $work, "فصل {$i}")->assertCreated();
        }
        $this->postJson("/v1/voices/{$work}/publish", ['rightsConfirmed' => true], $this->h($creator))->assertOk();

        return $work;
    }

    public function test_first_publication_notifies_followers_once_with_the_voice_id(): void
    {
        $creator = $this->register();
        $follower = $this->register();
        $install = (string) \Illuminate\Support\Str::uuid();
        $work = $this->draft($creator);
        $this->chapter($creator, $work, 'فصل')->assertCreated();
        $this->postJson("/v1/users/{$creator->userId}/follow", [], $this->h($follower))->assertSuccessful();
        $this->postJson('/v1/analytics/events', [
            'installId' => $install,
            'events' => [['eventId' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'app_open',
                'clientTime' => now()->getTimestampMs()]],
        ], $this->h($follower))->assertOk();

        $url = "/v1/voices/{$work}/publish";
        $this->postJson($url, [], $this->h($creator))->assertOk();
        $this->postJson($url, [], $this->h($creator))->assertOk();

        $messages = DB::table('push_messages')->where('voice_id', $work)->where('audience_detail', $follower->userId)->get();
        $this->assertCount(1, $messages);
        $this->assertDatabaseHas('push_deliveries', ['message_id' => $messages[0]->id, 'install_id' => $install]);
    }

    public function test_recording_a_book_chapter_by_chapter_and_publishing_it(): void
    {
        $creator = $this->register();
        $empty = $this->postJson('/v1/voices', ['title' => 'x'], $this->h($creator))->assertCreated()->json('id');
        $this->postJson('/v1/voices', ['title' => ''], $this->h($creator))->assertUnprocessable()->assertJsonPath('code', 'INVALID_TITLE');
        $this->postJson('/v1/voices', ['title' => 'x', 'category' => 'nope'], $this->h($creator))->assertUnprocessable()->assertJsonPath('code', 'INVALID_CATEGORY');
        $this->postJson('/v1/voices', ['title' => 'x', 'access' => 'PAID'], $this->h($creator))->assertUnprocessable()->assertJsonPath('code', 'INVALID_ACCESS');
        $work = $this->draft($creator, ['access' => 'GOLD']);

        $this->postJson("/v1/voices/{$work}/publish", ['rightsConfirmed' => true], $this->h($creator))->assertConflict()->assertJsonPath('code', 'NO_CHAPTERS');
        $this->chapter($creator, $work, 'پیش‌گفتار', 30_000)->assertCreated();
        $this->chapter($creator, $work, 'فصل یک', 90_000)->assertCreated();
        $this->post("/v1/voices/{$work}/chapters", ['title' => 'x', 'durationMs' => 5000, 'file' => self::file('a.pdf', self::samplePdf(2000))],
            $this->h($creator, ['Accept' => 'application/json']))->assertUnprocessable()->assertJsonPath('code', 'INVALID_FILE_TYPE');

        $detail = $this->getJson("/v1/voices/{$work}", $this->h($creator))->assertOk()->json();
        $this->assertSame(['DRAFT', 2, 120_000], [$detail['status'], $detail['chapterCount'], $detail['durationMs']]);
        [$intro, $one] = array_column($detail['chapters'], 'id');
        $this->putJson("/v1/voices/{$work}/chapters/order", ['chapterIds' => [$one, $intro]], $this->h($creator))->assertOk();
        $this->patchJson("/v1/voices/{$work}/chapters/{$intro}", ['title' => 'پایان'], $this->h($creator))->assertOk();
        $this->assertSame(['فصل یک', 'پایان'], array_column($this->getJson("/v1/voices/{$work}", $this->h($creator))->json('chapters'), 'title'));
        $this->post("/v1/voices/{$work}/cover", ['file' => self::file('c.png', self::samplePng())], $this->h($creator, ['Accept' => 'application/json']))->assertOk();

        // nobody else sees a draft
        $this->getJson("/v1/voices/{$work}")->assertNotFound();
        // No questions about rights: publishing needs nothing but a chapter.
        $this->postJson("/v1/voices/{$work}/publish", [], $this->h($creator))->assertOk()->assertJsonPath('status', 'PUBLISHED');
        $public = $this->getJson("/v1/voices/{$work}")->assertOk()->json();
        $this->assertSame('GOLD', $public['access']);
        $this->assertFalse($public['canListen']);
        $this->assertArrayNotHasKey('streamUrl', $public['chapters'][0]);
        $this->assertNotNull($public['coverUrl']);
        $this->get(parse_url($public['coverUrl'], PHP_URL_PATH))->assertOk();
        $this->assertTrue((bool) DB::table('users')->where('id', $creator->userId)->value('is_public'));
        $mine = $this->getJson('/v1/me/voices', $this->h($creator))->assertOk()->json();
        $this->assertEqualsCanonicalizing([$empty, $work], array_column($mine, 'id'));
    }

    public function test_the_creator_puts_their_recordings_in_their_own_order(): void
    {
        $creator = $this->register();
        $a = $this->published($creator, ['title' => 'اول'], 1);
        $b = $this->published($creator, ['title' => 'دوم'], 1);
        $draft = $this->draft($creator, ['title' => 'پیش‌نویس']);
        $mine = fn () => array_column($this->getJson('/v1/me/voices', $this->h($creator))->assertOk()->json(), 'id');
        $username = \App\Models\User::whereKey($creator->userId)->value('username');
        $page = fn () => array_column($this->getJson("/v1/creators/{$username}")->assertOk()->json('works'), 'id');

        $order = [$a, $draft, $b];
        $this->assertSame($order, array_column($this->putJson('/v1/me/voices/order', ['workIds' => $order], $this->h($creator))->assertOk()->json(), 'id'));
        $this->assertSame($order, $mine());
        $this->assertSame([$a, $b], $page(), 'the page shows the published ones, in the creator\'s order');
        $this->putJson('/v1/me/voices/order', ['workIds' => [$b, $a, $draft]], $this->h($creator))->assertOk();
        $this->assertSame([$b, $a], $page());

        // every recording once, and only one's own
        $this->putJson('/v1/me/voices/order', ['workIds' => [$a, $b]], $this->h($creator))->assertStatus(422)->assertJsonPath('code', 'INVALID_ORDER');
        $this->putJson('/v1/me/voices/order', ['workIds' => [$a, $a, $b]], $this->h($creator))->assertStatus(422);
        $other = $this->register();
        $this->putJson('/v1/me/voices/order', ['workIds' => [$a, $b, $draft]], $this->h($other))->assertStatus(422);
        // a new recording goes after the ordered ones until it is placed
        $c = $this->published($creator, ['title' => 'تازه'], 1);
        $this->assertSame([$b, $a, $c], $page());
    }

    public function test_free_works_play_for_anyone_and_gold_ones_for_gold_members(): void
    {
        $creator = $this->register();
        $listener = $this->register();
        $free = $this->published($creator);
        $paid = $this->published($creator, ['title' => 'بوف کور', 'access' => 'gold']);
        $this->assertSame('FREE', $this->getJson("/v1/voices/{$free}")->json('access'));

        $freeChapter = $this->getJson("/v1/voices/{$free}")->json('chapters.0');
        $this->get(parse_url($freeChapter['streamUrl'], PHP_URL_PATH))->assertOk()->assertHeader('Content-Type', 'audio/mpeg');

        $paidChapter = $this->getJson("/v1/voices/{$paid}", $this->h($creator))->json('chapters.0'); // the creator always listens
        $path = parse_url($paidChapter['streamUrl'], PHP_URL_PATH);
        $this->get($path)->assertUnauthorized();
        $this->get($path, $this->h($listener))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
        $this->postJson("/v1/voices/{$paid}/listen", ['positionMs' => 1000, 'listenedMs' => 1000], $this->h($listener))->assertForbidden();
        $this->assertFalse($this->getJson("/v1/voices/{$paid}", $this->h($listener))->json('canListen'));

        app(PremiumService::class)->grant($this->registerAdmin()->userId, null, $listener->userId, 30, null);
        $this->get($path, $this->h($listener))->assertOk();
        $detail = $this->getJson("/v1/voices/{$paid}", $this->h($listener))->json();
        $this->assertTrue($detail['canListen']);
        $this->assertNotNull($detail['chapters'][0]['streamUrl']);
    }

    public function test_listening_counts_listeners_and_completions(): void
    {
        $creator = $this->register();
        $listener = $this->register();
        $work = $this->published($creator);
        $chapter = $this->getJson("/v1/voices/{$work}")->json('chapters.0.id');
        $this->postJson("/v1/voices/{$work}/listen", ['chapterId' => $chapter, 'positionMs' => 30_000, 'listenedMs' => 30_000], $this->h($listener))->assertNoContent();
        $this->postJson("/v1/voices/{$work}/listen", ['chapterId' => $chapter, 'positionMs' => 120_000, 'listenedMs' => 90_000, 'completed' => true], $this->h($listener))->assertNoContent();
        $this->postJson("/v1/voices/{$work}/listen", ['positionMs' => 0, 'listenedMs' => 1000], $this->h($creator))->assertNoContent(); // the creator does not count

        $w = DB::table('voice_works')->where('id', $work)->first();
        $this->assertSame([1, 1, 120_000], [(int) $w->listeners, (int) $w->completions, (int) $w->listened_ms]);
        $mine = $this->getJson("/v1/voices/{$work}", $this->h($listener))->json('progress');
        $this->assertSame([$chapter, 120_000, true], [$mine['chapterId'], $mine['positionMs'], $mine['completed']]);
        $this->assertEquals(1.0, $this->getJson("/v1/voices/{$work}")->json('completionRate'));
    }

    public function test_reviews_replies_and_stars(): void
    {
        $creator = $this->register();
        $a = $this->register();
        $b = $this->register();
        $paid = $this->published($creator, ['access' => 'GOLD']);
        $this->postJson("/v1/voices/{$paid}/comments", ['body' => 'عالی', 'stars' => 5], $this->h($a))->assertForbidden()->assertJsonPath('code', 'GOLD_ONLY');
        $free = $this->published($creator);

        $review = $this->postJson("/v1/voices/{$free}/comments", ['body' => 'صدای گرمی دارید', 'stars' => 5], $this->h($a))->assertCreated()->json('id');
        $this->postJson("/v1/voices/{$free}/comments", ['body' => 'خوب بود', 'stars' => 3], $this->h($b))->assertCreated();
        $this->postJson("/v1/voices/{$free}/comments", ['body' => 'یک بار دیگر گوش دادم', 'stars' => 4], $this->h($a))->assertCreated(); // replaces a's review
        $this->postJson("/v1/voices/{$free}/comments", ['body' => 'ممنونم!', 'parentId' => $review], $this->h($creator))->assertCreated();
        $this->postJson("/v1/voices/{$free}/comments", ['body' => 'x', 'stars' => 5], $this->h($creator))->assertForbidden()->assertJsonPath('code', 'OWN_WORK');

        $detail = $this->getJson("/v1/voices/{$free}", $this->h($a))->json();
        $this->assertEquals([2, 3.5, 4], [$detail['ratingCount'], $detail['rating'], $detail['myStars']]);
        $comments = $this->getJson("/v1/voices/{$free}/comments")->json();
        $this->assertCount(2, $comments);
        $reviewOfA = collect($comments)->firstWhere('id', $review);
        $this->assertSame('ممنونم!', $reviewOfA['replies'][0]['body']);
        $this->assertTrue($reviewOfA['replies'][0]['byCreator']);

        $this->deleteJson("/v1/voices/{$free}/comments/{$review}", [], $this->h($b))->assertNotFound(); // not b's
        $this->deleteJson("/v1/voices/{$free}/comments/{$review}", [], $this->h($a))->assertNoContent();
        $this->assertEquals([1, 3.0], [$this->getJson("/v1/voices/{$free}")->json('ratingCount'), $this->getJson("/v1/voices/{$free}")->json('rating')]);
    }

    public function test_reports_hide_a_work_until_an_admin_decides(): void
    {
        $creator = $this->register();
        $work = $this->published($creator);
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'COPYRIGHT'], $this->h($creator))->assertUnprocessable()->assertJsonPath('code', 'OWN_CONTENT');
        $readers = [$this->register(), $this->register(), $this->register()];
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'COPYRIGHT', 'details' => 'کتاب ناشر دیگری است'], $this->h($readers[0]))->assertNoContent();
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'COPYRIGHT'], $this->h($readers[0]))->assertNoContent(); // once per reader
        $this->getJson("/v1/voices/{$work}")->assertOk();
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'SPAM'], $this->h($readers[1]))->assertNoContent();
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'INAPPROPRIATE'], $this->h($readers[2]))->assertNoContent();
        $this->getJson("/v1/voices/{$work}")->assertNotFound(); // hidden after three
        $this->assertSame('HIDDEN', $this->getJson("/v1/voices/{$work}", $this->h($creator))->json('status'));

        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $this->get(route('panel.voices'))->assertOk()->assertSee('شب‌های روشن')->assertSee('کتاب ناشر دیگری است');
        $this->post(route('panel.voices.decide'), ['targetType' => 'WORK', 'targetId' => $work, 'uphold' => 0])->assertSessionHas('ok');
        $this->getJson("/v1/voices/{$work}")->assertOk(); // dismissed: back
        $this->postJson('/v1/reports', ['targetType' => 'WORK', 'targetId' => $work, 'reason' => 'COPYRIGHT'], $this->h($this->register()))->assertNoContent();
        $this->post(route('panel.voices.decide'), ['targetType' => 'WORK', 'targetId' => $work, 'uphold' => 1])->assertSessionHas('ok');
        $this->assertSame('REMOVED', DB::table('voice_works')->where('id', $work)->value('status'));
        $this->postJson("/v1/voices/{$work}/publish", ['rightsConfirmed' => true], $this->h($creator))->assertForbidden()->assertJsonPath('code', 'WORK_REMOVED');
    }

    public function test_explore_ranks_what_the_listener_likes_and_suggests_creators(): void
    {
        $poet = $this->register();
        $storyteller = $this->register();
        $other = $this->register();
        $poem = $this->published($poet, ['title' => 'رباعی‌ها', 'category' => 'poetry']);
        $poem2 = $this->published($poet, ['title' => 'غزل‌ها', 'category' => 'poetry']);
        $poem3 = $this->published($poet, ['title' => 'قصیده‌ها', 'category' => 'poetry']);
        $story = $this->published($storyteller, ['title' => 'قصهٔ شب', 'category' => 'story']);
        $english = $this->published($other, ['title' => 'Night Tales', 'category' => 'story', 'language' => 'en']);

        // a listener who lives in poetry
        $listener = $this->register();
        $chapter = $this->getJson("/v1/voices/{$poem}")->json('chapters.0.id');
        $this->postJson("/v1/voices/{$poem}/listen", ['chapterId' => $chapter, 'positionMs' => 60_000, 'listenedMs' => 60_000], $this->h($listener))->assertNoContent();

        $page = $this->getJson('/v1/explore', $this->h($listener))->assertOk()->json();
        $forYou = array_column($page['forYou'], 'id');
        $this->assertSame('poetry', $page['forYou'][0]['category']);
        $this->assertLessThanOrEqual(2, count(array_intersect($forYou, [$poem, $poem2, $poem3]))); // at most two of one creator
        $this->assertNotNull($page['spotlight']);
        $this->assertSame(3, collect($page['categories'])->firstWhere('slug', 'poetry')['count']);
        $this->assertContains($poet->userId, array_column($page['creators'], 'id'));
        $this->assertNotContains($listener->userId, array_column($page['creators'], 'id'));

        // abroad, English works come first
        $abroad = $this->getJson('/v1/explore/categories/story', ['X-Device-Country' => 'US'])->json();
        $this->assertSame($english, $abroad[0]['id']);
        $this->assertSame($story, $this->getJson('/v1/explore/categories/story')->json('0.id'));

        // search and the creator's page
        $found = $this->getJson('/v1/voices/search?q=غزل')->json();
        $this->assertSame([$poem2], array_column($found['works'], 'id'));
        $username = DB::table('users')->where('id', $poet->userId)->value('username');
        $profile = $this->getJson("/v1/creators/{$username}", $this->h($listener))->assertOk()->json();
        $this->assertSame([3, false, false], [$profile['workCount'], $profile['followedByMe'], $profile['isMe']]);
        $this->postJson("/v1/users/{$poet->userId}/follow", [], $this->h($listener))->assertSuccessful();
        $this->assertTrue($this->getJson("/v1/creators/{$username}", $this->h($listener))->json('followedByMe'));
        $this->assertNotContains($poet->userId, array_column($this->getJson('/v1/explore', $this->h($listener))->json('creators'), 'id'));
    }
}
