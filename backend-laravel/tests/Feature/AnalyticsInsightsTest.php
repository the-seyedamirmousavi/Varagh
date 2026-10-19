<?php

namespace Tests\Feature;

use App\Support\EventLabels;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Screen flow, per-install visit counts and timelines, and the panel pages that show them. */
class AnalyticsInsightsTest extends TestCase
{
    private int $clock = 0;

    private function event(string $name, ?string $screen, int $open, array $props = []): array
    {
        return [
            'eventId' => (string) Str::uuid(), 'name' => $name, 'screen' => $screen, 'openIndex' => $open,
            'clientTime' => (int) (microtime(true) * 1000) - 60000 + (++$this->clock * 100), 'props' => $props,
        ];
    }

    private function send(string $install, array $events): void
    {
        $this->postJson('/v1/analytics/events', [
            'installId' => $install, 'appVersion' => '1.1.0', 'platform' => 'android', 'osVersion' => '14', 'deviceModel' => 'Pixel 8', 'locale' => 'fa',
            'events' => $events,
        ])->assertOk();
    }

    /** One reader who opens the store three times, the profile twice and the history once. */
    private function busyReader(): string
    {
        $install = (string) Str::uuid();
        $this->send($install, [
            $this->event('app_open', null, 1),
            $this->event('screen_view', 'library', 1, ['visit' => 1]),
            $this->event('tab_select', 'library', 1, ['tab' => 'store', 'from' => 'library', 'reselect' => false]),
            $this->event('screen_view', 'store', 1, ['from' => 'library', 'visit' => 1, 'prev_seconds' => 4]),
            $this->event('tab_select', 'store', 1, ['tab' => 'profile', 'from' => 'store', 'reselect' => false]),
            $this->event('screen_view', 'profile', 1, ['from' => 'store', 'visit' => 1, 'prev_seconds' => 20]),
            $this->event('tab_select', 'profile', 1, ['tab' => 'store', 'from' => 'profile', 'reselect' => false]),
            $this->event('screen_view', 'store', 1, ['from' => 'profile', 'visit' => 2, 'prev_seconds' => 6]),
            $this->event('store_filters_toggle', 'store', 1, ['open' => true]),
            $this->event('tab_select', 'store', 1, ['tab' => 'profile', 'from' => 'store', 'reselect' => false]),
            $this->event('screen_view', 'profile', 1, ['from' => 'store', 'visit' => 2, 'prev_seconds' => 30]),
            $this->event('tab_select', 'profile', 1, ['tab' => 'store', 'from' => 'profile', 'reselect' => false]),
            $this->event('screen_view', 'store', 1, ['from' => 'profile', 'visit' => 3, 'prev_seconds' => 2]),
            $this->event('tab_select', 'store', 1, ['tab' => 'history', 'from' => 'store', 'reselect' => false]),
            $this->event('screen_view', 'history', 1, ['from' => 'store', 'visit' => 1, 'prev_seconds' => 10]),
            $this->event('app_background', null, 1, ['foreground_seconds' => 90]),
            $this->event('app_foreground', null, 1, ['background_seconds' => 30]),
        ]);

        return $install;
    }

    public function test_flow_counts_visits_per_screen_and_how_often_one_reader_came_back(): void
    {
        $install = $this->busyReader();
        $flow = $this->getJson('/v1/admin/analytics/flow?days=30', $this->h($this->registerAdmin()))->assertOk()->json();

        $screens = array_column($flow['screens'], null, 'screen');
        $this->assertSame(3, $screens['store']['visits']);
        $this->assertSame(2, $screens['profile']['visits']);
        $this->assertSame(1, $screens['history']['visits']);
        $this->assertSame(3, $screens['store']['maxByOneInstall']);
        $this->assertEquals(20.0, $screens['store']['avgSeconds']); // left the store after 20, 30 and 10 seconds
        $this->assertEquals(4.0, $screens['profile']['avgSeconds']); // left the profile after 6 and 2 seconds

        $transitions = [];
        foreach ($flow['transitions'] as $t) {
            $transitions[$t['from'].'>'.$t['to']] = $t['count'];
        }
        $this->assertSame(2, $transitions['store>profile']);
        $this->assertSame(2, $transitions['profile>store']);

        $tabs = array_column($flow['tabs'], null, 'tab');
        $this->assertSame(3, $tabs['store']['taps']);
        $this->assertSame(2, $tabs['profile']['taps']);
        $this->assertSame(1, $tabs['history']['taps']);

        $this->assertSame(90.0, (float) $flow['session']['avgForegroundSeconds']);
        $this->assertSame(30.0, (float) $flow['session']['avgBackgroundSeconds']);
        $bucket = array_column($flow['visitBuckets']['store'], 'installs', 'label');
        $this->assertSame(1, $bucket['2-3']);
        $this->assertNotEmpty($install);
    }

    public function test_install_detail_lists_totals_and_a_timeline_per_launch(): void
    {
        $install = $this->busyReader();
        $this->send($install, [$this->event('app_open', null, 2), $this->event('screen_view', 'library', 2, ['visit' => 1])]);
        $admin = $this->registerAdmin();

        $d = $this->getJson("/v1/admin/analytics/installs/$install", $this->h($admin))->assertOk()->json();
        $visits = $d['screenVisits'];
        ksort($visits);
        $this->assertSame(['history' => 1, 'library' => 2, 'profile' => 2, 'store' => 3], $visits);
        $this->assertSame(2, $d['openCount']);
        $this->assertSame([2, 1], array_column($d['launches'], 'openIndex')); // newest launch first
        $this->assertSame(3, $d['tabTaps']['store']);
        $this->assertSame('app_open', $d['launches'][1]['events'][0]['name']); // oldest first inside a launch

        $this->getJson('/v1/admin/analytics/installs/'.Str::uuid(), $this->h($admin))->assertNotFound();
        $this->getJson("/v1/admin/analytics/installs/$install", $this->h($this->register()))->assertForbidden();
    }

    public function test_panel_pages_show_the_details(): void
    {
        $install = $this->busyReader();
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);

        $this->get('/admin/analytics/screens')->assertOk()->assertSee('فروشگاه')->assertSee('نمایه')->assertSee('فروشگاه ← نمایه');
        $this->get('/admin/analytics/installs')->assertOk()->assertSee('Pixel 8');
        $this->get('/admin/analytics/installs?q=pixel')->assertOk()->assertSee('Pixel 8');
        $this->get('/admin/analytics/installs?q=nothingmatches')->assertOk()->assertDontSee('Pixel 8');
        $this->get("/admin/analytics/installs/$install")->assertOk()->assertSee('اجرای شمارهٔ 1')->assertSee('رفتن به صفحه')->assertSee('از فروشگاه');
        $this->get('/admin/analytics/events')->assertOk()->assertSee('زدن تب پایین');
        $this->get("/admin/analytics/events?installId=$install&name=screen_view")->assertOk();
        $this->get('/admin/analytics/installs/'.Str::uuid())->assertRedirect()->assertSessionHas('error');
        $this->get('/admin')->assertOk()->assertSee('نیاز به توجه')->assertSee('کار سریع');
    }

    public function test_labels(): void
    {
        $this->assertSame('1 دقیقه و 15 ثانیه', EventLabels::duration(75));
        $this->assertSame('—', EventLabels::duration(null));
        $this->assertSame('فروشگاه', EventLabels::screen('store'));
        $this->assertSame('mystery', EventLabels::screen('mystery'));
        $this->assertStringContainsString('بار 3', EventLabels::describe(['name' => 'screen_view', 'screen' => 'store', 'props' => ['from' => 'profile', 'visit' => 3, 'prev_seconds' => 9]]));
    }
}
