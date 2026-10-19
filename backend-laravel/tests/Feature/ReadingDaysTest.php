<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Exact reading time per device and day, recorded as sessions arrive. */
class ReadingDaysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['varagh.analytics.timezone' => 'UTC']); // days are UTC days here, so the arithmetic below is plain
    }

    private function readSession(string $install, Carbon $start, int $seconds, int $pages = 10, ?string $eventId = null): void
    {
        $end = $start->copy()->addSeconds($seconds);
        $this->postJson('/v1/analytics/events', [
            'installId' => $install, 'deviceModel' => 'Pixel', 'appVersion' => '1.1.0', 'platform' => 'android',
            'events' => [[
                'eventId' => $eventId ?? (string) Str::uuid(), 'name' => 'reading_session', 'screen' => 'reader', 'openIndex' => 1,
                'clientTime' => $end->getTimestampMs(),
                'props' => ['seconds' => $seconds, 'pages_read' => $pages, 'started_at' => $start->getTimestampMs(), 'ended_at' => $end->getTimestampMs()],
            ]],
        ])->assertOk();
    }

    private function day(string $install, string $day): ?object
    {
        return DB::table('analytics_reading_days')->where('install_id', $install)->where('day', $day)->first();
    }

    public function test_sessions_add_up_per_device_and_day(): void
    {
        $install = (string) Str::uuid();
        $other = (string) Str::uuid();
        $d = Carbon::now('UTC')->subDays(3)->startOfDay();
        $this->readSession($install, $d->copy()->addHours(9), 1200, 12);
        $this->readSession($install, $d->copy()->addHours(20), 600, 5);
        $this->readSession($other, $d->copy()->addHours(9), 300, 2);

        $row = $this->day($install, $d->format('Y-m-d'));
        $this->assertSame([1800, 2, 17], [(int) $row->seconds, (int) $row->sessions, (int) $row->pages]);
        $this->assertSame(300, (int) $this->day($other, $d->format('Y-m-d'))->seconds);
    }

    public function test_a_session_that_crosses_midnight_is_split_between_the_two_days(): void
    {
        $install = (string) Str::uuid();
        $midnight = Carbon::now('UTC')->subDays(2)->startOfDay(); // the start of the second day
        $this->readSession($install, $midnight->copy()->subMinutes(20), 1800, 30); // 20 minutes before midnight, 10 after

        $before = $this->day($install, $midnight->copy()->subDay()->format('Y-m-d'));
        $after = $this->day($install, $midnight->format('Y-m-d'));
        $this->assertSame(1200, (int) $before->seconds);
        $this->assertSame(600, (int) $after->seconds);
        $this->assertSame(30, (int) $before->pages + (int) $after->pages, 'pages are shared out, none lost');
        $this->assertSame(1, (int) $before->sessions + (int) $after->sessions, 'it is still one session');
    }

    public function test_a_retried_batch_is_not_counted_twice_and_nonsense_is_ignored(): void
    {
        $install = (string) Str::uuid();
        $d = Carbon::now('UTC')->subDay()->startOfDay()->addHours(10);
        $id = (string) Str::uuid();
        $this->readSession($install, $d, 900, 4, $id);
        $this->readSession($install, $d, 900, 4, $id);
        $this->assertSame(900, (int) $this->day($install, $d->format('Y-m-d'))->seconds);

        $this->readSession((string) Str::uuid(), $d, 0);
        $this->assertSame(0, DB::table('analytics_reading_days')->where('seconds', 0)->count());
        // an absurd session length is capped at 12 hours
        $big = (string) Str::uuid();
        $this->postJson('/v1/analytics/events', ['installId' => $big, 'events' => [[
            'eventId' => (string) Str::uuid(), 'name' => 'reading_session', 'clientTime' => Carbon::now()->subHour()->getTimestampMs(), 'props' => ['seconds' => 999999, 'pages_read' => 1],
        ]]])->assertOk();
        $this->assertSame(12 * 3600, (int) DB::table('analytics_reading_days')->where('install_id', $big)->sum('seconds'));
    }

    public function test_the_admin_report_lists_every_day_and_ranks_devices(): void
    {
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        $d = Carbon::now('UTC')->subDays(2)->startOfDay();
        $this->readSession($a, $d->copy()->addHours(8), 3600, 40);
        $this->readSession($a, $d->copy()->addDay()->addHours(8), 1800, 20);
        $this->readSession($b, $d->copy()->addHours(8), 600, 5);
        $admin = $this->registerAdmin();

        $r = $this->getJson('/v1/admin/analytics/reading?days=7', $this->h($admin))->assertOk()->json();
        $this->assertCount(7, $r['perDay']);
        $days = array_column($r['perDay'], null, 'day');
        $this->assertSame([2, 70], [$days[$d->format('Y-m-d')]['readers'], $days[$d->format('Y-m-d')]['minutes']]);
        $this->assertSame(30, $days[$d->copy()->addDay()->format('Y-m-d')]['minutes']);
        $this->assertSame(0, $days[Carbon::now('UTC')->format('Y-m-d')]['minutes']);
        $this->assertSame($a, $r['perInstall'][0]['installId']);
        $this->assertEquals([90, 2, 45], [$r['perInstall'][0]['minutes'], $r['perInstall'][0]['activeDays'], $r['perInstall'][0]['avgMinutesPerActiveDay']]);
        $this->assertSame(2, $r['activeReaders']);

        $one = $this->getJson("/v1/admin/analytics/reading?days=7&installId=$b", $this->h($admin))->assertOk()->json();
        $this->assertSame(1, $one['activeReaders']);
        $this->assertSame(10, array_sum(array_column($one['perDay'], 'minutes')));

        $csv = $this->get('/v1/admin/analytics/reading.csv', $this->h($admin))->assertOk();
        $this->assertStringContainsString($a, $csv->streamedContent());
        $this->getJson('/v1/admin/analytics/reading', $this->h($this->register()))->assertForbidden();
    }

    public function test_erasing_a_device_removes_its_reading_days_and_the_panel_shows_them(): void
    {
        $install = (string) Str::uuid();
        $this->readSession($install, Carbon::now('UTC')->subDay()->startOfDay()->addHours(7), 2400, 15);
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        $this->get('/admin/analytics/reading')->assertOk()->assertSee('مطالعهٔ روزانه')->assertSee('40');
        $this->get("/admin/analytics/installs/$install")->assertOk()->assertSee('مطالعهٔ روزانهٔ این گوشی');
        $this->get('/admin')->assertOk()->assertSee('دقیقه‌های مطالعه در هر روز');
        $this->get('/admin/analytics/reading/export')->assertOk();

        $this->deleteJson("/v1/analytics/installs/$install")->assertNoContent();
        $this->assertSame(0, DB::table('analytics_reading_days')->where('install_id', $install)->count());
    }
}
