<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The survey in the app and «نظرها و نظرسنجی» in the panel. */
class FeedbackTest extends TestCase
{
    public function test_readers_send_feedback_with_or_without_an_account(): void
    {
        $phone = (string) Str::uuid();
        $this->getJson('/v1/config', ['X-Install-Id' => $phone])->assertOk()
            ->assertJsonPath('survey.enabled', true)->assertJsonPath('survey.firstAfterDays', 14);
        DB::table('analytics_installs')->where('install_id', $phone)->update(['device_model' => 'Redmi 9']);

        $this->postJson('/v1/feedback', ['rating' => 4, 'category' => 'suggestion', 'message' => 'حالت شب بهتر شود', 'trigger' => 'periodic', 'appVersion' => '1.3.0'],
            ['X-Install-Id' => $phone])->assertCreated();
        $reader = $this->register();
        $this->postJson('/v1/feedback', ['message' => 'دانلود کند است', 'category' => 'BUG'], $this->h($reader, ['X-Install-Id' => (string) Str::uuid()]))->assertCreated();
        // an expired token does not lose the reader's words
        $this->postJson('/v1/feedback', ['rating' => 5], ['Authorization' => 'Bearer stale', 'X-Install-Id' => $phone])->assertCreated();

        $this->postJson('/v1/feedback', [], ['X-Install-Id' => $phone])->assertStatus(422)->assertJsonPath('code', 'EMPTY_FEEDBACK');
        $this->postJson('/v1/feedback', ['rating' => 9], ['X-Install-Id' => $phone])->assertStatus(422);

        $first = DB::table('feedback')->where('install_id', $phone)->orderBy('id')->first();
        $this->assertSame(['SUGGESTION', 'periodic', 'Redmi 9', '1.3.0'], [$first->category, $first->trigger, $first->device_model, $first->app_version]);
        $this->assertSame($reader->userId, DB::table('feedback')->where('category', 'BUG')->value('user_id'));
        $this->assertSame(3, DB::table('feedback')->count());

        // a stuck button cannot flood the panel
        $this->postJson('/v1/feedback', ['rating' => 3], ['X-Install-Id' => $phone])->assertCreated();
        $this->postJson('/v1/feedback', ['rating' => 3], ['X-Install-Id' => $phone])->assertCreated();
        $this->postJson('/v1/feedback', ['rating' => 3], ['X-Install-Id' => $phone])->assertCreated();
        $this->postJson('/v1/feedback', ['rating' => 3], ['X-Install-Id' => $phone])->assertStatus(429);
    }

    public function test_the_panel_sets_the_survey_and_reads_the_answers(): void
    {
        $admin = $this->registerAdmin();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'admin password 123']);
        $phone = (string) Str::uuid();
        $this->postJson('/v1/feedback', ['rating' => 2, 'category' => 'CRITICISM', 'message' => 'فروشگاه گاهی خالی است'], ['X-Install-Id' => $phone])->assertCreated();

        $this->get('/admin/feedback')->assertOk()->assertSee('فروشگاه گاهی خالی است')->assertSee('انتقاد')->assertSee('2.0 ★');
        $this->get('/admin/feedback?rating=5')->assertOk()->assertDontSee('فروشگاه گاهی خالی است');
        $this->get('/admin/feedback?category=CRITICISM&unread=1')->assertOk()->assertSee('فروشگاه گاهی خالی است');

        $this->post('/admin/feedback/settings', ['enabled' => '0', 'first_after_days' => 21, 'every_days' => 60, 'question' => 'نظرتان درباره ورق؟'])->assertSessionHas('ok');
        $this->getJson('/v1/config')->assertJsonPath('survey.enabled', false)->assertJsonPath('survey.firstAfterDays', 21)
            ->assertJsonPath('survey.everyDays', 60)->assertJsonPath('survey.question', 'نظرتان درباره ورق؟');

        $this->post('/admin/feedback/read')->assertSessionHas('ok');
        $this->assertSame(0, DB::table('feedback')->where('read', false)->count());
        $this->deleteJson("/v1/analytics/installs/$phone")->assertNoContent();
        $this->assertSame(0, DB::table('feedback')->count(), 'erasing a phone erases what it sent');
    }
}
