<?php

namespace Tests\Feature;

use App\Services\Analytics\ChurnAnalysis;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** «چرا رفتند؟»: the last session of a phone that went away, the errors it met and the probable cause. */
class ChurnTest extends TestCase
{
    private const F = 'Y-m-d H:i:s.u';

    /** One session of events, [$minutesAgo] before now; each event: [name, screen, props]. */
    private function appSession(string $install, Carbon $at, int $openIndex, array $events): void
    {
        $list = [];
        foreach ($events as $i => [$name, $screen, $props]) {
            $list[] = ['eventId' => (string) Str::uuid(), 'name' => $name, 'screen' => $screen, 'openIndex' => $openIndex,
                'clientTime' => $at->copy()->addSeconds($i * 20)->getTimestampMs(), 'props' => $props];
        }
        $this->postJson('/v1/analytics/events', ['installId' => $install, 'deviceModel' => 'Galaxy A10', 'appVersion' => '1.3.0', 'platform' => 'android', 'events' => $list])->assertOk();
    }

    private function gone(string $install, Carbon $alive, bool $tracked, int $opens): void
    {
        DB::table('analytics_installs')->where('install_id', $install)->update([
            'first_seen_at' => $alive->copy()->subDays(3)->format(self::F), 'last_seen_at' => $alive->format(self::F),
            'last_ping_at' => $tracked ? $alive->format(self::F) : null, 'open_count' => $opens,
        ]);
    }

    private function serverError(string $install, Carbon $at, int $status, string $method, string $path, string $code): void
    {
        DB::table('api_logs')->insert(['created_at' => $at->format('Y-m-d H:i:s'), 'method' => $method, 'path' => $path, 'status' => $status,
            'duration_ms' => 40, 'install_id' => $install, 'error_code' => $code, 'error_message' => 'x']);
    }

    public function test_each_phone_that_went_away_gets_its_last_session_and_a_probable_cause(): void
    {
        $at = Carbon::now('UTC')->subDays(6)->startOfHour();
        $book = (string) Str::uuid();

        // opened the app, went to the store, opened a book, the download failed on the server, removed the app
        $broken = (string) Str::uuid();
        $this->appSession($broken, $at, 2, [
            ['app_open', null, []], ['screen_view', 'library', []], ['screen_view', 'store', []],
            ['store_book_view', 'book_detail', ['title' => 'بوف کور']], ['app_error', 'book_detail', ['where' => 'store_download', 'kind' => 'server', 'code' => 500]],
        ]);
        $this->serverError($broken, $at->copy()->addMinute(), 500, 'GET', "/v1/books/$book/content", 'INTERNAL');
        $this->gone($broken, $at->copy()->addMinutes(2), true, 2);

        // no network in the store
        $offline = (string) Str::uuid();
        $this->appSession($offline, $at, 1, [['app_open', null, []], ['screen_view', 'store', []], ['app_error', 'store', ['where' => 'store_list', 'kind' => 'network']]]);
        $this->gone($offline, $at->copy()->addMinutes(2), true, 1);

        // crashed in the reader, opened once more, then removed
        $crashed = (string) Str::uuid();
        $this->appSession($crashed, $at->copy()->subHour(), 3, [['app_open', null, []], ['screen_view', 'reader', []]]);
        $this->appSession($crashed, $at, 4, [['app_open', null, []], ['app_crash', 'reader', ['crashed_at' => $at->copy()->subMinutes(30)->getTimestampMs(), 'exception' => 'IllegalStateException', 'at' => 'PdfDocument.render:120']]]);
        $this->gone($crashed, $at->copy()->addMinutes(2), true, 4);

        // an old version, opened once, nothing wrong, never came back
        $looked = (string) Str::uuid();
        $this->appSession($looked, $at, 1, [['app_open', null, []], ['screen_view', 'library', []]]);
        $this->gone($looked, Carbon::now('UTC')->subDays(9), false, 1);

        // a reader who read, and is still around: not counted
        $staying = (string) Str::uuid();
        $this->appSession($staying, Carbon::now('UTC')->subHour(), 5, [['app_open', null, []], ['book_opened', 'reader', ['title' => 'x']]]);
        DB::table('analytics_installs')->where('install_id', $staying)->update(['last_ping_at' => Carbon::now('UTC')->format(self::F)]);
        $this->serverError($staying, Carbon::now('UTC')->subHour(), 404, 'GET', '/v1/books/'.Str::uuid(), 'NOT_FOUND');

        $this->assertSame(4, app(ChurnAnalysis::class)->refresh());
        $this->assertSame(0, app(ChurnAnalysis::class)->refresh(), 'written once');
        $row = fn (string $id) => DB::table('install_churn')->where('install_id', $id)->first();

        $this->assertSame('CRASH', $row($crashed)->cause);
        $this->assertSame('crash:IllegalStateException@PdfDocument.render:120', $row($crashed)->cause_detail);
        $this->assertSame('SERVER_ERROR', $row($broken)->cause);
        $this->assertSame('500 GET /v1/books/{id}/content INTERNAL', $row($broken)->cause_detail);
        $this->assertSame('store', $row($broken)->last_screen);
        $journey = array_column(json_decode($row($broken)->journey, true), 'v');
        $this->assertContains('store_book_view · بوف کور', $journey);
        $this->assertContains('500 GET /v1/books/{id}/content INTERNAL', $journey);
        $this->assertSame('NETWORK', $row($offline)->cause);
        $this->assertSame(['LEFT', 'FIRST_LOOK'], [$row($looked)->kind, $row($looked)->cause]);
        $this->assertNull($row($staying));

        $report = app(ChurnAnalysis::class)->report(30);
        $this->assertSame(4, $report['total']);
        $this->assertSame(3, $report['fixable']);
        $this->assertSame(1, $report['byCause']['SERVER_ERROR']);
        $sigs = array_column($report['errors'], 'sig');
        $this->assertContains('500 GET /v1/books/{id}/content INTERNAL', $sigs);

        // the old version is opened again: it is no longer counted
        $this->getJson('/v1/config', ['X-Install-Id' => $looked]);
        $this->postJson('/v1/analytics/events', ['installId' => $looked, 'events' => [['eventId' => (string) Str::uuid(), 'name' => 'app_open', 'clientTime' => Carbon::now()->getTimestampMs()]]])->assertOk();
        app(ChurnAnalysis::class)->refresh();
        $this->assertNotNull($row($looked)->returned_at);
        $this->assertSame(3, app(ChurnAnalysis::class)->report(30)['total']);
    }

    public function test_the_panel_shows_why_they_left(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $at = Carbon::now('UTC')->subDays(6);
        $broken = (string) Str::uuid();
        $this->appSession($broken, $at, 1, [['app_open', null, []], ['screen_view', 'store', []]]);
        $this->serverError($broken, $at->copy()->addSeconds(30), 503, 'GET', '/v1/books', 'SETUP_PROBLEM');
        $this->gone($broken, $at->copy()->addMinute(), true, 1);

        $this->get('/admin/analytics/churn')->assertOk()->assertSee('چرا رفتند؟')->assertSee('خطای سرور')->assertSee('503 GET /v1/books SETUP_PROBLEM');
        $this->get('/admin/analytics/churn?cause=SERVER_ERROR&days=7&kind=REMOVED')->assertOk()->assertSee('Galaxy A10');
        $this->get("/admin/analytics/installs/$broken")->assertOk()->assertSee('اپ را حذف کرده است')->assertSee('خطاهای سرور برای این گوشی');
        $this->get('/admin')->assertOk();
    }

    public function test_failures_are_described_in_words(): void
    {
        $this->assertSame('دانلود کتاب: اینترنت وصل نبود', ChurnAnalysis::describe('app:store_download/network'));
        $this->assertSame('خطای سرور 500 GET /v1/x', ChurnAnalysis::describe('500 GET /v1/x'));
        $this->assertSame('422 POST /v1/me/avatar EMPTY_FILE', ChurnAnalysis::signature(422, 'post', '/v1/me/avatar', 'EMPTY_FILE'));
        $this->assertSame('404 GET /v1/books/{id}/audio/tracks/{n}/stream', ChurnAnalysis::signature(404, 'GET', '/v1/books/'.Str::uuid().'/audio/tracks/12/stream', null));
    }
}
