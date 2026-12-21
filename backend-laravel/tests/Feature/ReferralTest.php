<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Session;
use Tests\TestCase;

/** «دوستانت را بیاور»: a code and a link per reader; every 5 friends who start reading give 90 days of gold. */
class ReferralTest extends TestCase
{
    private string $bookId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bookId = $this->publishedBook($this->registerAdmin(), self::unique('Free'), 0, self::samplePdf(3000), 0)['id'];
    }

    private function install(int $n): string
    {
        return sprintf('3f2b6c1e-0000-4000-8000-%012d', $n);
    }

    private function read(Session $who, int $minutes, string $install): void
    {
        $start = Carbon::now()->subMinutes($minutes + 1)->getTimestampMs();
        $this->postJson('/v1/sessions', [['bookId' => $this->bookId, 'startedAt' => $start, 'endedAt' => $start + $minutes * 60_000, 'pagesRead' => 3]],
            $this->h($who, ['X-Install-Id' => $install]))->assertNoContent();
    }

    private function invite(string $code, int $n): Session
    {
        $friend = $this->register();
        $this->postJson('/v1/me/referral/redeem', ['code' => $code], $this->h($friend, ['X-Install-Id' => $this->install($n)]))->assertOk();
        $this->read($friend, 12, $this->install($n));

        return $friend;
    }

    public function test_five_friends_who_read_make_the_inviter_gold_for_three_months(): void
    {
        $inviter = $this->register();
        $me = $this->getJson('/v1/me/referral', $this->h($inviter))->assertOk()->json();
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{6}$/', $me['code']);
        $this->assertStringEndsWith('/i/'.$me['code'], $me['link']);
        $this->assertSame([0, 0, 5, 90], [$me['qualified'], $me['progress'], $me['every'], $me['rewardDays']]);
        $this->assertSame($me['code'], $this->getJson('/v1/me/referral', $this->h($inviter))->json('code')); // the same code each time
        $name = DB::table('users')->where('id', $inviter->userId)->value('username');
        $this->get('/i/'.strtolower($me['code']))->assertOk()->assertSee($name)->assertSee($me['code']);
        $this->get('/i/NOPE99')->assertOk()->assertSee('این کد دعوت پیدا نشد');

        // the rules
        $this->postJson('/v1/me/referral/redeem', ['code' => $me['code']], $this->h($inviter))->assertUnprocessable()->assertJsonPath('code', 'OWN_CODE');
        $first = $this->register();
        $this->postJson('/v1/me/referral/redeem', ['code' => 'ZZZZZZ'], $this->h($first))->assertNotFound();
        $state = $this->postJson('/v1/me/referral/redeem', ['code' => ' '.strtolower($me['code']).' '], $this->h($first, ['X-Install-Id' => $this->install(1)]))->assertOk()->json();
        $this->assertSame([$name, false], [$state['invitedBy'], $state['canRedeem']]);
        $this->postJson('/v1/me/referral/redeem', ['code' => $me['code']], $this->h($first))->assertConflict()->assertJsonPath('code', 'ALREADY_INVITED');

        // a friend counts after ten minutes of reading or listening
        $this->read($first, 4, $this->install(1));
        $this->assertSame([0, 1], [$this->getJson('/v1/me/referral', $this->h($inviter))->json('qualified'), $this->getJson('/v1/me/referral', $this->h($inviter))->json('pending')]);
        $this->read($first, 7, $this->install(1));
        $this->assertSame(1, $this->getJson('/v1/me/referral', $this->h($inviter))->json('qualified'));

        for ($n = 2; $n <= 4; $n++) {
            $this->invite($me['code'], $n);
        }
        $this->assertFalse($this->getJson('/v1/premium', $this->h($inviter))->json('status.active'));
        // a second account on a phone that was already invited does not count
        $this->invite($me['code'], 4);
        $this->assertSame(1, DB::table('referrals')->where('status', 'REJECTED')->where('reject_reason', 'SAME_DEVICE')->count());
        $this->assertFalse($this->getJson('/v1/premium', $this->h($inviter))->json('status.active'));

        $this->invite($me['code'], 5); // the fifth
        $status = $this->getJson('/v1/premium', $this->h($inviter))->json('status');
        $this->assertSame([true, 'REFERRAL'], [$status['active'], $status['source']]);
        $this->assertEqualsWithDelta(Carbon::now()->addDays(90)->getTimestampMs(), $status['endsAt'], 5000);
        $after = $this->getJson('/v1/me/referral', $this->h($inviter))->json();
        $this->assertSame([5, 0, 1], [$after['qualified'], $after['progress'], $after['rewards']]);

        // more reading by the same friends gives nothing twice
        $this->read($first, 20, $this->install(1));
        $this->assertSame(1, DB::table('referral_rewards')->count());
        $this->assertSame(1, DB::table('premium_subscriptions')->where('source', 'REFERRAL')->count());
    }

    public function test_codes_are_for_new_accounts(): void
    {
        $inviter = $this->register();
        $code = $this->getJson('/v1/me/referral', $this->h($inviter))->json('code');
        $old = $this->register();
        DB::table('users')->where('id', $old->userId)->update(['created_at' => Carbon::now()->subDays(8)->format('Y-m-d H:i:s.u')]);
        $this->assertFalse($this->getJson('/v1/me/referral', $this->h($old))->json('canRedeem'));
        $this->postJson('/v1/me/referral/redeem', ['code' => $code], $this->h($old))->assertForbidden()->assertJsonPath('code', 'TOO_LATE');
        $this->postJson('/v1/me/referral/redeem', ['code' => $code])->assertUnauthorized();
    }
}
