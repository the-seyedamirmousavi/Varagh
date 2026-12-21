<?php

namespace Tests\Feature;

use App\Services\Analytics\Retention;
use App\Support\ChartScale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Session;
use Tests\TestCase;

/** The store with an expired token, «پرمطالعه‌ترین‌ها», notifications from the panel and the installs/removals report. */
class EngagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['varagh.analytics.timezone' => 'UTC']);
    }

    private function panelAdmin(): Session
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123'])->assertRedirect(route('panel.dashboard'));

        return $admin;
    }

    /** One reading session of [$minutes] reported by [$install], signed in as [$s] when given. */
    private function read(string $install, int $minutes, ?Session $s = null, ?Carbon $at = null): void
    {
        $end = ($at ?? Carbon::now('UTC')->subHour())->copy();
        $this->postJson('/v1/analytics/events', [
            'installId' => $install, 'deviceModel' => 'Pixel', 'appVersion' => '1.3.0', 'platform' => 'android',
            'events' => [[
                'eventId' => (string) Str::uuid(), 'name' => 'reading_session', 'screen' => 'reader', 'openIndex' => 1,
                'clientTime' => $end->getTimestampMs(), 'props' => ['seconds' => $minutes * 60, 'pages_read' => 3],
            ]],
        ], $this->h($s))->assertOk();
    }

    // ---------------------------------------------------------------- the store with an old token

    public function test_the_store_lists_ignore_an_expired_token_but_other_calls_still_ask_for_a_new_one(): void
    {
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, self::unique('Store'), 'FREE', self::samplePdf(2048), 0);
        $stale = ['Authorization' => 'Bearer not-a-valid-token'];

        $this->getJson('/v1/books', $stale)->assertOk()->assertJsonFragment(['id' => $book['id']]);
        $this->getJson('/v1/categories', $stale)->assertOk();
        $this->getJson('/v1/books/banners', $stale)->assertOk();
        $this->getJson('/v1/books/authors', $stale)->assertOk();
        // the book's own page keeps asking for a fresh token: what a gold member may read depends on it
        $this->getJson("/v1/books/{$book['id']}", $stale)->assertUnauthorized()->assertJsonPath('code', 'TOKEN_EXPIRED');
        // without any token everything public still works, and a missing token is not "expired"
        $this->getJson("/v1/books/{$book['id']}")->assertOk();
        $this->getJson('/v1/me')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
    }

    public function test_the_request_log_can_leave_out_routine_token_renewals(): void
    {
        $this->panelAdmin();
        $this->getJson('/v1/library', ['Authorization' => 'Bearer expired'])->assertUnauthorized();
        $this->getJson('/v1/me')->assertUnauthorized();

        $this->get('/admin/logs')->assertOk()->assertDontSee('<b>TOKEN_EXPIRED</b>', false)->assertSee('/v1/me');
        $this->get('/admin/logs?renewals=1')->assertOk()->assertSee('<b>TOKEN_EXPIRED</b>', false);
    }

    // ---------------------------------------------------------------- leaderboard

    public function test_readers_are_ranked_by_minutes_and_everyone_can_see_it(): void
    {
        $alice = $this->register();
        $bob = $this->register();
        $quiet = $this->register();
        $this->read($a = (string) Str::uuid(), 50, $alice);
        $this->read((string) Str::uuid(), 30, $alice); // a second phone of the same reader adds up
        $this->read((string) Str::uuid(), 45, $bob);
        $this->read((string) Str::uuid(), 400, $bob, Carbon::now('UTC')->subDays(20)); // last month: not this week
        $anon = (string) Str::uuid();
        $this->read($anon, 500); // no account: never listed

        $week = $this->getJson('/v1/leaderboard?period=week')->assertOk()->json();
        $this->assertSame([$alice->userId, $bob->userId], array_column($week['items'], 'userId'));
        $this->assertSame([80, 45], array_column($week['items'], 'minutes'));
        $this->assertSame(1, $week['items'][0]['rank']);
        $this->assertNull($week['me']);
        $this->assertArrayNotHasKey('email', $week['items'][0]);

        $month = $this->getJson('/v1/leaderboard?period=month', $this->h($bob))->assertOk()->json();
        $this->assertSame($bob->userId, $month['items'][0]['userId']);
        $this->assertTrue($month['items'][0]['isMe']);
        $this->assertSame(['rank' => 1, 'minutes' => 445, 'signedIn' => true], $month['me']);

        // a reader without minutes is told so; a phone without an account sees its own minutes
        $this->assertSame(['rank' => null, 'minutes' => 0, 'signedIn' => true], $this->getJson('/v1/leaderboard', $this->h($quiet))->json('me'));
        $this->assertSame(['rank' => null, 'minutes' => 500, 'signedIn' => false], $this->getJson('/v1/leaderboard', ['X-Install-Id' => $anon])->json('me'));
        // an expired token does not hide the list
        $this->getJson('/v1/leaderboard', ['Authorization' => 'Bearer stale'])->assertOk()->assertJsonCount(2, 'items');
        // a reader's page behind the list opens for everyone too (no account, or an expired token); following needs one
        $aliceName = DB::table('users')->where('id', $alice->userId)->value('username');
        $page = $this->getJson("/v1/users/$aliceName")->assertOk()->json();
        $this->assertSame($alice->userId, $page['id']);
        $this->assertFalse($page['isFollowedByMe']);
        $this->getJson("/v1/users/$aliceName", ['Authorization' => 'Bearer stale'])->assertOk();
        $this->postJson("/v1/users/{$alice->userId}/follow")->assertUnauthorized();
        // a disabled account leaves the list (at the next refresh of the one-minute cache)
        DB::table('users')->where('id', $alice->userId)->update(['enabled' => false]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame([$bob->userId], array_column($this->getJson('/v1/leaderboard')->json('items'), 'userId'));
    }

    public function test_a_readers_page_lists_the_books_they_finished(): void
    {
        $reader = $this->register();
        $name = DB::table('users')->where('id', $reader->userId)->value('username');
        $admin = $this->registerAdmin();
        $book = $this->publishedBook($admin, 'بوف کور', 0, self::samplePdf(2000), 0);
        $catalogBook = \App\Models\Book::findOrFail($book['id']);
        $catalogBook->author = 'صادق هدایت';
        $catalogBook->refreshNormalizedKey();
        $catalogBook->save();
        $this->postJson('/v1/library', ['bookMeta' => ['title' => 'بوف کور', 'author' => 'صادق هدایت'], 'status' => 'FINISHED', 'rating' => 5], $this->h($reader))->assertSuccessful();
        $this->postJson('/v1/library', ['bookMeta' => ['title' => 'کتاب شخصی'], 'status' => 'FINISHED'], $this->h($reader))->assertSuccessful();
        $this->postJson('/v1/library', ['bookMeta' => ['title' => 'هنوز می‌خوانم'], 'status' => 'READING'], $this->h($reader))->assertSuccessful();

        $page = $this->getJson("/v1/users/$name")->assertOk()->json();
        $this->assertSame(['بوف کور'], array_column($page['finishedBooks'], 'title'));
        $this->assertSame('صادق هدایت', $page['finishedBooks'][0]['author']);
        $this->assertSame(5, $page['finishedBooks'][0]['rating']);
        $this->assertSame(2, $page['booksFinished']);
        $this->assertFalse($page['isGold']);
        $this->assertSame(0, $page['followers']);
        $this->assertSame(0, $page['readingMinutes']);
    }

    // ---------------------------------------------------------------- notifications

    public function test_a_notification_reaches_one_phone_once_and_its_tap_is_counted(): void
    {
        $this->panelAdmin();
        $phone = (string) Str::uuid();
        $other = (string) Str::uuid();
        $this->getJson('/v1/config', ['X-Install-Id' => $phone]);
        $this->getJson('/v1/config', ['X-Install-Id' => $other]);

        $this->get('/admin/push?install='.$phone)->assertOk()->assertSee($phone);
        $this->post('/admin/push', ['title' => 'سلام', 'body' => 'کتاب تازه آمد', 'audience' => 'INSTALL', 'detail' => $phone])
            ->assertRedirect(route('panel.push'))->assertSessionHas('ok');

        $this->getJson('/v1/inbox')->assertStatus(400);
        $this->assertSame([], $this->getJson('/v1/inbox', ['X-Install-Id' => $other])->assertOk()->json('messages'));
        // notifications switched off on the phone: it checks in, the message waits
        $this->assertSame([], $this->getJson('/v1/inbox?deliver=0', ['X-Install-Id' => $phone])->assertOk()->json('messages'));
        $this->assertNotNull(DB::table('analytics_installs')->where('install_id', $phone)->value('last_ping_at'));
        $messages = $this->getJson('/v1/inbox', ['X-Install-Id' => $phone])->assertOk()->json('messages');
        $this->assertCount(1, $messages);
        $this->assertSame(['سلام', 'کتاب تازه آمد'], [$messages[0]['title'], $messages[0]['body']]);
        $this->assertSame([], $this->getJson('/v1/inbox', ['X-Install-Id' => $phone])->json('messages'), 'picked up only once');

        $this->postJson("/v1/inbox/{$messages[0]['id']}/opened", [], ['X-Install-Id' => $phone])->assertNoContent();
        $row = DB::table('push_deliveries')->where('install_id', $phone)->first();
        $this->assertNotNull($row->delivered_at);
        $this->assertNotNull($row->opened_at);
        $this->assertNotNull(DB::table('analytics_installs')->where('install_id', $phone)->value('last_ping_at'), 'asking is the daily sign of life');
        $this->get('/admin/push')->assertOk()->assertSee('سلام');
        $this->assertSame(1, $this->rows('audit_log', ['action' => 'PUSH_SENT']));
    }

    public function test_groups_and_readers_can_be_addressed_and_bad_targets_are_refused(): void
    {
        $this->panelAdmin();
        $reader = $this->register();
        $this->read($p1 = (string) Str::uuid(), 5, $reader);
        $this->read($p2 = (string) Str::uuid(), 5, $reader);
        $this->read($idle = (string) Str::uuid(), 5);
        DB::table('analytics_installs')->where('install_id', $idle)->update(['last_seen_at' => Carbon::now('UTC')->subDays(20)->format('Y-m-d H:i:s.u')]);

        $this->post('/admin/push', ['title' => 'ب', 'body' => 'برای همهٔ گوشی‌های یک نفر', 'audience' => 'USER', 'detail' => '@'.DB::table('users')->where('id', $reader->userId)->value('username')])
            ->assertSessionHas('ok');
        $this->assertCount(1, $this->getJson('/v1/inbox', ['X-Install-Id' => $p1])->json('messages'));
        $this->assertCount(1, $this->getJson('/v1/inbox', ['X-Install-Id' => $p2])->json('messages'));
        $this->assertSame([], $this->getJson('/v1/inbox', ['X-Install-Id' => $idle])->json('messages'));

        $this->post('/admin/push', ['title' => 'ج', 'body' => 'دلمان تنگ شده', 'audience' => 'INACTIVE_7D'])->assertSessionHas('ok');
        $this->assertCount(1, $this->getJson('/v1/inbox', ['X-Install-Id' => $idle])->json('messages'));
        $this->assertSame([], $this->getJson('/v1/inbox', ['X-Install-Id' => $p1])->json('messages'));

        $this->post('/admin/push', ['title' => 'د', 'body' => 'x', 'audience' => 'USER', 'detail' => 'nobody-here'])->assertSessionHas('error');
        $this->post('/admin/push', ['title' => 'د', 'body' => 'x', 'audience' => 'INSTALL', 'detail' => (string) Str::uuid()])->assertSessionHas('error');
        $this->post('/admin/push', ['title' => '', 'body' => 'x', 'audience' => 'ALL'])->assertSessionHasErrors('title');
        $this->post('/admin/push', ['title' => 'د', 'body' => 'x', 'audience' => 'ALL', 'book_id' => (string) Str::uuid()])->assertSessionHas('error');
        $this->assertSame(2, DB::table('push_messages')->count());
    }

    public function test_an_expired_notification_is_not_delivered_and_erasing_a_phone_removes_its_deliveries(): void
    {
        $this->panelAdmin();
        $phone = (string) Str::uuid();
        $this->getJson('/v1/config', ['X-Install-Id' => $phone]);
        $this->post('/admin/push', ['title' => 'کوتاه', 'body' => 'یک روزه', 'audience' => 'ALL', 'days' => 1])->assertSessionHas('ok');

        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->assertSame([], $this->getJson('/v1/inbox', ['X-Install-Id' => $phone])->json('messages'));
        $this->deleteJson("/v1/analytics/installs/$phone")->assertNoContent();
        $this->assertSame(0, $this->rows('push_deliveries', ['install_id' => $phone]));
    }

    // ---------------------------------------------------------------- installs and removals

    public function test_a_phone_that_stops_checking_in_counts_as_removed_until_it_shows_up_again(): void
    {
        $fmt = 'Y-m-d H:i:s.u';
        $now = Carbon::now('UTC');
        $gone = (string) Str::uuid();
        $kept = (string) Str::uuid();
        $old = (string) Str::uuid();
        foreach ([$gone, $kept, $old] as $id) {
            $this->getJson('/v1/config', ['X-Install-Id' => $id]);
        }
        DB::table('analytics_installs')->where('install_id', $gone)->update([
            'first_seen_at' => $now->copy()->subDays(9)->format($fmt), 'last_seen_at' => $now->copy()->subDays(8)->format($fmt),
            'last_ping_at' => $now->copy()->subDays(6)->format($fmt),
        ]);
        DB::table('analytics_installs')->where('install_id', $kept)->update(['last_ping_at' => $now->copy()->subHours(5)->format($fmt)]);
        // an old version (no check-ins) not seen for 40 days: "lost", not "removed"
        DB::table('analytics_installs')->where('install_id', $old)->update([
            'first_seen_at' => $now->copy()->subDays(60)->format($fmt), 'last_seen_at' => $now->copy()->subDays(40)->format($fmt),
        ]);

        $r = Retention::report(14);
        $this->assertSame([3, 2, 1, 1, 1], [$r['installsTotal'], $r['tracked'], $r['removed'], $r['lost'], $r['stillInstalled']]);
        $day = $now->copy()->subDays(6)->toDateString();
        $this->assertSame(1, collect($r['daily'])->firstWhere('day', $day)['removals']);
        $this->assertTrue(collect($r['daily'])->firstWhere('day', $day)['final']);
        $this->assertFalse(end($r['daily'])['final']);

        // the battery saver let go: the phone checks in again and is no longer counted as removed
        $this->getJson('/v1/inbox', ['X-Install-Id' => $gone])->assertOk();
        $this->assertSame(0, Retention::report(14)['removed']);
    }

    public function test_the_dashboard_and_charts_render_with_data(): void
    {
        $this->panelAdmin();
        $reader = $this->register();
        $this->read((string) Str::uuid(), 25, $reader);
        $this->get('/admin')->assertOk()->assertSee('نصب و حذف اپ')->assertSee('پرمطالعه‌ترین‌های این هفته')
            ->assertSee(DB::table('users')->where('id', $reader->userId)->value('username'));
        $this->get('/admin/analytics')->assertOk();
        $this->get('/admin/analytics/reading')->assertOk();
        $install = DB::table('analytics_installs')->value('install_id');
        $this->get("/admin/analytics/installs/$install")->assertOk()->assertSee('اعلان به این گوشی');
        $this->get("/admin/users/{$reader->userId}")->assertOk()->assertSee('اعلان به این کاربر');
    }

    public function test_chart_axes_are_round_and_trends_compare_halves(): void
    {
        $this->assertSame([0, 1], ChartScale::ticks(0));
        $this->assertSame([0, 1, 2, 3], ChartScale::ticks(3));
        $this->assertSame([0, 50, 100, 150], ChartScale::ticks(137));
        $this->assertSame([0, 1000, 2000, 3000, 4000], ChartScale::ticks(3900));
        $this->assertSame('1.2k', ChartScale::short(1200));
        $this->assertSame('15k', ChartScale::short(15000));
        $this->assertSame('950', ChartScale::short(950));
        $t = ChartScale::trend([1, 1, 1, 2, 2, 2]);
        $this->assertSame(['recent' => 6, 'before' => 3, 'percent' => 100, 'days' => 3], $t);
        $this->assertNull(ChartScale::trend([0, 0, 5, 5])['percent']);
        $this->assertNull(ChartScale::trend([])['percent']);
    }
}
