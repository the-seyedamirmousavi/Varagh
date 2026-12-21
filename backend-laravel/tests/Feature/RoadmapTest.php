<?php

namespace Tests\Feature;

use App\Services\Roadmap\Roadmap;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** «نقشهٔ اهداف»: the phases from resources/roadmap.json, measured from the database, on the dashboard and its own page. */
class RoadmapTest extends TestCase
{
    private function login(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
    }

    /** [$n] phones; [$back] of them came back a week after installing. */
    private function installs(int $n, int $back): void
    {
        $now = Carbon::now('UTC');
        for ($i = 0; $i < $n; $i++) {
            DB::table('analytics_installs')->insert([
                'install_id' => (string) Str::uuid(), 'open_count' => 1,
                'first_seen_at' => $now->copy()->subDays(10)->format('Y-m-d H:i:s.u'),
                'last_seen_at' => ($i < $back ? $now->copy()->subDay() : $now->copy()->subDays(9))->format('Y-m-d H:i:s.u'),
            ]);
        }
    }

    public function test_the_way_is_measured_from_the_database_and_the_file(): void
    {
        $this->assertSame(['P0', 'P1', 'P2', 'P3'], array_column(Roadmap::definition(), 'id'));
        $this->installs(50, 15);
        app(Roadmap::class)->refresh();
        $map = app(Roadmap::class)->state();

        $p0 = $map['phases'][0];
        $this->assertSame('P0', $map['current']['id']);
        $this->assertSame(['current', 'locked', 'locked', 'locked'], array_column($map['phases'], 'status'));
        $byMetric = array_column($p0['criteria'], null, 'metric');
        $this->assertEquals(50, $byMetric['mau']['value']);            // 50 of 100
        $this->assertEqualsWithDelta(0.30, $byMetric['d7_retention']['value'], 0.0001); // 15 of 50 came back
        $this->assertTrue($byMetric['d7_retention']['met']);           // 30% >= 20%
        // progress = mean of min(value / target, 1): mau .5, retention 1, books 0, episodes 0
        $this->assertEqualsWithDelta(0.375, $p0['progress'], 0.0001);
        // the whole way = 15 (P0's weight) × .375 of 100
        $this->assertEqualsWithDelta(0.05625, $map['whole'], 0.0001);
        $this->assertSame('none', array_column($map['phases'][1]['criteria'], null, 'metric')['invited_post_gold_retention']['source']);
    }

    public function test_values_by_hand_and_the_phase_by_hand(): void
    {
        $roadmap = app(Roadmap::class);
        $roadmap->setManual('invited_post_gold_retention', 0.15);
        $roadmap->setPhase('P2');
        $map = $roadmap->state();
        $this->assertSame(['done', 'done', 'current', 'locked'], array_column($map['phases'], 'status'));
        $this->assertTrue($map['chosenByHand']);
        $p1 = array_column($map['phases'][1]['criteria'], null, 'metric')['invited_post_gold_retention'];
        $this->assertSame('manual', $p1['source']);
        $this->assertTrue($p1['met']);
        // 15 + 35 for the phases behind us, P2 has nothing yet
        $this->assertEqualsWithDelta(0.50, $map['whole'], 0.0001);
        // "<": the biggest creator's share must stay under 30%; 60% counts as half way
        $roadmap->setManual('top_creator_share', 0.60);
        $share = array_column($roadmap->state()['phases'][3]['criteria'], null, 'metric')['top_creator_share'];
        $this->assertFalse($share['met']);
        $this->assertEqualsWithDelta(0.5, $share['ratio'], 0.0001);
        $roadmap->setPhase(null);
        $this->assertSame('P0', $roadmap->state()['current']['id']);
    }

    public function test_the_dashboard_card_and_the_page(): void
    {
        $this->login();
        $this->get('/admin')->assertOk()->assertSee('نقشهٔ اهداف')->assertSee('از مسیر')->assertSee('روز در این فاز');
        $this->get(route('panel.roadmap'))->assertOk()->assertSee('شما اینجا هستید')->assertSee('آماده‌سازی')
            ->assertSee('شرط عبور')->assertSee('تصمیم بعدی بعد از رسیدن به این مرحله')->assertSee('بدون داده')
            ->assertSee('روشن کردن سیستم دعوت'); // every text from resources/roadmap.json

        // a percentage is typed as a percent
        $this->post(route('panel.roadmap.manual'), ['metric' => 'invited_post_gold_retention', 'value' => '15'])->assertSessionHas('ok');
        $this->assertEqualsWithDelta(0.15, json_decode(DB::table('app_settings')->where('key', 'roadmap')->value('value'), true)['manual']['invited_post_gold_retention'], 0.0001);
        $this->post(route('panel.roadmap.manual'), ['metric' => 'nonsense', 'value' => '1'])->assertSessionHas('error');
        $this->post(route('panel.roadmap.phase'), ['phase' => 'P1'])->assertSessionHas('ok');
        $this->get(route('panel.roadmap'))->assertSee('(دستی)');
        $this->post(route('panel.roadmap.phase'), ['phase' => 'P9'])->assertSessionHas('error');
        $this->post(route('panel.roadmap.refresh'))->assertSessionHas('ok');
    }
}
