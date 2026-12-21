<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\Session;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    private function event(string $name, ?string $screen, ?int $openIndex, array $props = []): array
    {
        return [
            'eventId' => (string) Str::uuid(), 'name' => $name, 'screen' => $screen, 'openIndex' => $openIndex,
            'clientTime' => (int) (microtime(true) * 1000), 'props' => $props,
        ];
    }

    private function send(string $install, array $events, ?Session $session = null)
    {
        return $this->postJson('/v1/analytics/events', [
            'installId' => $install, 'appVersion' => '1.1.0', 'platform' => 'android', 'osVersion' => '14',
            'deviceModel' => 'Pixel', 'locale' => 'fa-IR-u-ca-persian-nu-arabext', 'events' => $events,
        ], $this->h($session));
    }

    public function test_first_launch_is_recorded_with_what_the_reader_did(): void
    {
        $install = (string) Str::uuid();
        $title = self::unique('کتاب');
        $this->send($install, [
            $this->event('app_open', null, 1, ['first_open' => true]),
            $this->event('screen_view', 'library', 1),
            $this->event('screen_view', 'store', 1),
            $this->event('book_added', 'library', 1, ['title' => $title, 'pages' => 120, 'source' => 'device']),
        ])->assertOk()->assertJsonPath('accepted', 4)->assertJsonPath('duplicates', 0);

        $admin = $this->registerAdmin();
        $log = $this->getJson("/v1/admin/analytics/events?installId=$install&firstLaunchOnly=true", $this->h($admin))->assertOk()->json();
        $this->assertCount(4, $log);
        $names = array_column($log, 'name');
        sort($names);
        $this->assertSame(['app_open', 'book_added', 'screen_view', 'screen_view'], $names);
        $added = array_values(array_filter($log, fn ($e) => $e['name'] === 'book_added'))[0];
        $this->assertSame($title, $added['props']['title']);
    }

    public function test_open_counts_follow_the_apps_own_counter_and_retries_are_harmless(): void
    {
        $install = (string) Str::uuid();
        $first = [$this->event('app_open', null, 1)];
        $this->send($install, $first)->assertJsonPath('accepted', 1);
        $this->send($install, $first)->assertJsonPath('accepted', 0)->assertJsonPath('duplicates', 1);
        $this->send($install, [$this->event('app_open', null, 2), $this->event('app_open', null, 3)]);

        $admin = $this->registerAdmin();
        $mine = array_values(array_filter($this->getJson('/v1/admin/analytics/installs?size=200', $this->h($admin))->assertOk()->json(),
            fn ($i) => $i['installId'] === $install))[0] ?? null;
        $this->assertNotNull($mine);
        $this->assertSame(3, $mine['openCount']);
        $this->assertSame(3, $mine['eventCount']);
        $this->assertSame('Pixel', $mine['deviceModel']);
    }

    public function test_junk_is_dropped_not_stored(): void
    {
        $install = (string) Str::uuid();
        $this->send($install, [$this->event('book_added', null, 1, [
            'title' => str_repeat('x', 500), 'Bad Key!' => 'dropped', 'nested' => ['a' => 1], 'count' => 3,
        ])])->assertOk();
        $this->send($install, [$this->event('Bad Name', null, 1)])->assertStatus(422);
        $this->send($install, array_fill(0, 101, $this->event('screen_view', 'x', 1)))->assertStatus(422);

        $admin = $this->registerAdmin();
        $stored = $this->getJson("/v1/admin/analytics/events?installId=$install", $this->h($admin))->json('0.props');
        $this->assertSame(200, strlen($stored['title']));
        $this->assertArrayNotHasKey('Bad Key!', $stored);
        $this->assertArrayNotHasKey('nested', $stored);
        $this->assertSame(3, $stored['count']);
    }

    public function test_signed_in_readers_are_linked_to_their_install(): void
    {
        $reader = $this->register();
        $install = (string) Str::uuid();
        $this->send($install, [$this->event('login_succeeded', 'login', 2, ['method' => 'phone'])], $reader)->assertOk();
        $admin = $this->registerAdmin();
        $this->assertSame($reader->userId, $this->getJson("/v1/admin/analytics/events?installId=$install", $this->h($admin))->json('0.userId'));
    }

    public function test_summary_answers_what_readers_need(): void
    {
        $install = (string) Str::uuid();
        $book = self::unique('Summary book');
        $this->send($install, [
            $this->event('app_open', null, 1),
            $this->event('store_search', 'store', 1, ['query' => 'Hafez']),
            $this->event('store_download', 'book_detail', 1, ['title' => $book, 'genre' => 'poetry']),
        ]);
        $admin = $this->registerAdmin();
        $summary = $this->getJson('/v1/admin/analytics/summary?days=7', $this->h($admin))->assertOk()->json();
        $this->assertGreaterThanOrEqual(1, $summary['installsTotal']);
        $this->assertGreaterThanOrEqual(1, $summary['opensTotal']);
        $firstNames = array_column($summary['firstSessionActions'], 'name');
        $this->assertContains('store_search', $firstNames);
        $this->assertContains('store_download', $firstNames);
        $this->assertContains('hafez', array_column($summary['topSearches'], 'detail'));
        $this->assertContains($book, array_column($summary['topBooks'], 'detail'));
        $this->assertNotEmpty($summary['daily']);
        $this->assertNotEmpty($summary['openCountBuckets']);
    }

    public function test_csv_export_is_safe_for_spreadsheets(): void
    {
        $install = (string) Str::uuid();
        $this->send($install, [$this->event('book_added', null, 1, ['title' => '=HYPERLINK("http://evil")'])]);
        $admin = $this->registerAdmin();
        $csv = $this->get("/v1/admin/analytics/export.csv?installId=$install", $this->h($admin))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFid,time,install_id", $csv);
        $this->assertStringContainsString($install, $csv);
        $this->assertStringContainsString('book_added', $csv);
        // the title sits inside the JSON cell, so no cell may itself begin with a formula character
        $this->assertStringNotContainsString(',"=', $csv);
        $this->assertStringNotContainsString(',=', $csv);
        $this->assertSame("\"'=SUM(1)\"", \App\Http\Controllers\AnalyticsController::csv('=SUM(1)'));
    }

    public function test_an_install_can_be_erased_and_only_admins_read_the_log(): void
    {
        $install = (string) Str::uuid();
        $this->send($install, [$this->event('app_open', null, 1)])->assertOk();
        $reader = $this->register();
        $this->getJson('/v1/admin/analytics/summary', $this->h($reader))->assertForbidden();
        $this->getJson('/v1/admin/analytics/summary')->assertUnauthorized();

        $this->deleteJson("/v1/analytics/installs/$install")->assertNoContent();
        $admin = $this->registerAdmin();
        $this->assertSame([], $this->getJson("/v1/admin/analytics/events?installId=$install", $this->h($admin))->json());
    }

    public function test_analytics_can_be_switched_off(): void
    {
        config(['varagh.analytics.enabled' => false]);
        $this->send((string) Str::uuid(), [$this->event('app_open', null, 1)])->assertNotFound()->assertJsonPath('code', 'ANALYTICS_DISABLED');
        $this->getJson('/v1/config')->assertJsonPath('analyticsEnabled', false);
    }
}
