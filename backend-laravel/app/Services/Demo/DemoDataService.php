<?php

namespace App\Services\Demo;

use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Services\Admin\DemoContentService;
use App\Services\Business\BusinessService;
use App\Services\Commerce\PremiumService;
use App\Services\Identity\AuthService;
use App\Services\Voices\VoiceCommunityService;
use App\Services\Voices\VoiceService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sample data for trying the whole app on a development server (never in production): demo books, two creators in
 * business mode with real, playable recordings, a crowd of gold listeners who paid in rials or dollars, months of
 * listening, closed months with earnings, invitations, withdrawals and reviews. And the stand-in sign-in: the app's
 * login screen lists the demo accounts and signs in with one tap (config varagh.auth.demo_login).
 */
class DemoDataService
{
    /** key => [username, display name, what it shows] */
    public const ACCOUNTS = [
        'reader' => ['demo_reader', 'کتاب‌خوان نمونه', 'حساب معمولی؛ ۳ دوست دعوت کرده'],
        'gold' => ['demo_gold', 'عضو طلایی نمونه', 'اشتراک طلایی فعال؛ صداهای طلایی را می‌شنود'],
        'creator' => ['demo_sara', 'صدای سارا', 'سازنده با حالت کسب‌وکار، درآمد و داشبورد'],
        'creator2' => ['demo_omid', 'امید راوی', 'سازندهٔ دوم، پادکستر'],
    ];

    private const IBAN = 'IR270170000000100324200001';

    public function __construct(
        private readonly AuthService $auth,
        private readonly BusinessService $business,
        private readonly VoiceService $voices,
        private readonly VoiceCommunityService $community,
        private readonly PremiumService $premium,
        private readonly AccountingService $accounts,
    ) {
    }

    public static function enabled(): bool
    {
        return (bool) config('varagh.auth.demo_login') && ! app()->environment('production');
    }

    /** What the login screen lists. */
    public static function accounts(): array
    {
        if (! self::enabled()) {
            return [];
        }

        return array_map(fn ($k, $a) => ['key' => $k, 'name' => $a[1], 'description' => $a[2]], array_keys(self::ACCOUNTS), self::ACCOUNTS);
    }

    /** The stand-in sign-in: a session for a demo account (made on the spot if the data was not seeded). */
    public function signIn(string $key, ?string $userAgent): array
    {
        if (! self::enabled()) {
            throw ApiException::forbidden('DEMO_DISABLED', 'Demo sign-in is off on this server');
        }
        $a = self::ACCOUNTS[$key] ?? throw ApiException::notFound('DEMO_ACCOUNT_NOT_FOUND', 'No such demo account');

        return $this->auth->issueFor($this->user($a[0], $a[1]), $userAgent);
    }

    private function user(string $username, string $name, ?Carbon $created = null): User
    {
        $u = User::where('username', $username)->first();
        if ($u === null) {
            $now = ($created ?? Carbon::now())->format('Y-m-d H:i:s.u');
            $u = User::create([
                'id' => (string) Str::uuid(), 'email' => $username.'@demo.varagh.local', 'username' => $username, 'display_name' => $name,
                'bio' => '', 'is_public' => true, 'roles' => 'USER', 'enabled' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $u;
    }

    // ---------------------------------------------------------------- seeding

    /** Fills the database. [$fresh]: first removes earlier demo data (and, on a development server, the accounts). */
    public function seed(bool $fresh, callable $say): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Demo data is for development servers only');
        }
        if ($fresh) {
            $this->wipe($say);
        }
        $tz = AccountingService::timezone();
        $now = Carbon::now();

        // books of the store
        $admin = User::where('roles', 'like', '%ADMIN%')->first();
        $demoBooks = app(DemoContentService::class);
        if ($admin !== null && $demoBooks->available() && $demoBooks->installedIds() === []) {
            try {
                $demoBooks->install($admin->id);
                $say('کتاب‌های نمونهٔ فروشگاه نصب شد');
            } catch (\Throwable $e) {
                $say('کتاب‌های نمونه نصب نشد ('.$e->getMessage().')؛ بقیه ادامه دارد');
            }
        }

        // two creators in business mode
        $sara = $this->user('demo_sara', 'سارا رستمی', $now->copy()->subMonths(7));
        $omid = $this->user('demo_omid', 'امید راوی', $now->copy()->subMonths(6));
        $this->business->setEnabled($sara->id, true);
        $this->business->update($sara->id, [
            'kind' => 'NARRATOR', 'brandName' => 'صدای سارا', 'headline' => 'گویندهٔ کتاب‌های کلاسیک فارسی', 'city' => 'شیراز',
            'about' => 'ده سال است کتاب‌های کلاسیک فارسی را با صدای خودم برای شنونده‌ها می‌خوانم؛ از شعر حافظ تا داستان‌های کوتاه.',
            'categories' => ['story', 'poetry'], 'instagram' => 'sara.voice', 'contactEmail' => 'sara@demo.varagh.local',
        ]);
        $this->business->setPayout($sara->id, self::IBAN, 'سارا رستمی');
        DB::table('business_profiles')->where('user_id', $sara->id)->update(['verified' => true]);
        $this->business->setEnabled($omid->id, true);
        $this->business->update($omid->id, [
            'kind' => 'PODCASTER', 'brandName' => 'امید راوی', 'headline' => 'پادکست کتاب و فلسفه به زبان ساده', 'city' => 'تهران',
            'about' => 'هر هفته یک کتاب را باز می‌کنم و ایده‌هایش را به زبان ساده تعریف می‌کنم.', 'categories' => ['philosophy', 'booktalk'],
            'telegram' => 'omid_ravi',
        ]);
        $say('دو سازنده با حالت کسب‌وکار: demo_sara و demo_omid');

        // recordings with playable chapters
        $works = [];
        foreach ([
            [$sara, 'شازده کوچولو', 'story', 'GOLD', 4, 'روایت صوتی شازده کوچولو؛ داستانی برای همهٔ سن‌ها.'],
            [$sara, 'غزل‌های حافظ', 'poetry', 'GOLD', 3, 'گزیده‌ای از غزل‌های حافظ با خوانش آرام.'],
            [$sara, 'قصه‌های شب', 'kids', 'FREE', 3, 'قصه‌های کوتاه برای پیش از خواب.'],
            [$omid, 'فلسفه به زبان ساده', 'philosophy', 'GOLD', 4, 'از سقراط تا امروز، در چند قسمت کوتاه.'],
            [$omid, 'گپ کتاب هفته', 'booktalk', 'FREE', 2, 'هر قسمت، گپی دربارهٔ یک کتاب خواندنی.'],
        ] as $i => [$creator, $title, $category, $access, $chapters, $about]) {
            $existing = DB::table('voice_works')->where('creator_id', $creator->id)->where('title', $title)->value('id');
            if ($existing !== null) {
                $works[] = DB::table('voice_works')->where('id', $existing)->first();
                continue;
            }
            // sample creators are gold from the start (the conditions of «مدل درآمد» are for real creators)
            $w = $this->voices->create($creator->id, ['title' => $title, 'category' => $category, 'language' => 'fa', 'access' => 'FREE', 'rights' => 'PUBLIC_DOMAIN', 'description' => $about]);
            if ($access === 'GOLD') {
                DB::table('voice_works')->where('id', $w->id)->update(['access' => 'GOLD']);
                $w->access = 'GOLD';
            }
            for ($c = 1; $c <= $chapters; $c++) {
                $file = $this->tone(220 + 40 * $i + 15 * $c, 24);
                $this->voices->addChapter($creator->id, $w->id, new UploadedFile($file, "chapter{$c}.wav", 'audio/wav', null, true), "بخش {$c}", 24_000);
                @unlink($file);
            }
            $this->voices->publish($creator->id, $w->id, true);
            DB::table('voice_works')->where('id', $w->id)->update(['published_at' => $now->copy()->subDays(150 - $i * 20)->format('Y-m-d H:i:s.u')]);
            $works[] = DB::table('voice_works')->where('id', $w->id)->first();
        }
        $say('۵ صدا با فصل‌های قابل پخش منتشر شد (۳ طلایی، ۲ رایگان)');

        // gold listeners who paid (rials or dollars) over the last months, and their listening
        $plans = [
            'IRR' => $this->plan('یک‌ماهه', 30, 3_000_000, 499),
        ];
        $planId = $plans['IRR'];
        $rate = (int) config('varagh.region.irr_per_usd', 1_000_000);
        $listeners = [];
        for ($n = 1; $n <= 24; $n++) {
            $listeners[] = $this->user(sprintf('demo_listener%02d', $n), 'شنوندهٔ '.$n, $now->copy()->subMonths(6));
        }
        $gold = array_filter($works, fn ($w) => $w->access === 'GOLD');
        $free = array_filter($works, fn ($w) => $w->access === 'FREE');
        mt_srand(1404);
        $orders = 0;
        foreach ($listeners as $k => $u) {
            if (DB::table('premium_subscriptions')->where('user_id', $u->id)->exists()) {
                continue;
            }
            // each one: monthly memberships for a few months in a row, some paid in dollars (crypto)
            $usd = $k % 4 === 0;
            $startMonthsAgo = 4 - ($k % 4);
            $start = $now->copy()->subMonthsNoOverflow($startMonthsAgo)->startOfMonth()->addDays($k % 20)->setTime(10, 0);
            for ($m = 0; $m < $startMonthsAgo + 1 && $start->isPast(); $m++) {
                $orderId = (string) Str::uuid();
                DB::table('premium_orders')->insert([
                    'id' => $orderId, 'install_id' => null, 'user_id' => $u->id, 'plan_id' => $planId, 'plan_name' => 'یک‌ماهه', 'days' => 30,
                    'amount' => $usd ? 499 : 3_000_000, 'currency' => $usd ? 'USD' : 'IRR', 'status' => 'PAID', 'provider' => $usd ? 'CRYPTO_SANDBOX' : 'SANDBOX',
                    'provider_reference' => 'demo-'.$orderId, 'payment_id' => 'demo', 'paid_at' => $start->format('Y-m-d H:i:s.u'),
                    'created_at' => $start->format('Y-m-d H:i:s.u'), 'updated_at' => $start->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('premium_subscriptions')->insert([
                    'id' => (string) Str::uuid(), 'install_id' => null, 'user_id' => $u->id, 'source' => 'PURCHASE', 'order_id' => $orderId,
                    'starts_at' => $start->format('Y-m-d H:i:s.u'), 'ends_at' => $start->copy()->addDays(30)->format('Y-m-d H:i:s.u'),
                    'created_at' => $start->format('Y-m-d H:i:s.u'), 'updated_at' => $start->format('Y-m-d H:i:s.u'),
                ]);
                $this->accounts->recordPremiumSale(DB::table('premium_orders')->where('id', $orderId)->first());
                $orders++;
                // listening during this membership: gold recordings (paid minutes) and free ones
                for ($d = 0; $d < 30; $d += 1 + ($k % 3)) {
                    $day = $start->copy()->addDays($d);
                    if ($day->isFuture()) {
                        break;
                    }
                    $favorite = array_values($gold)[($k + $d) % count($gold)];
                    $this->minutes($u->id, $favorite, true, (8 + mt_rand(0, 30)) * 60_000, $day, $tz);
                    if ($d % 4 === 0) {
                        $this->minutes($u->id, array_values($free)[$d % count($free)], true, (5 + mt_rand(0, 15)) * 60_000, $day, $tz);
                    }
                }
                $start = $start->copy()->addDays(30);
            }
        }
        $say("۲۴ شنوندهٔ طلایی با {$orders} پرداخت (کارت و ارز دیجیتال) و دقیقه‌های شنیدن در چند ماه");

        // listeners who are not gold: views without earnings
        foreach (array_slice($listeners, 0, 12) as $k => $u) {
            for ($d = 0; $d < 60; $d += 3) {
                $this->minutes($u->id, array_values($free)[$k % count($free)], false, (4 + mt_rand(0, 20)) * 60_000, $now->copy()->subDays($d), $tz);
            }
        }
        foreach ($works as $w) {
            $stats = DB::table('listening_minutes')->where('target_id', $w->id)->selectRaw('count(distinct reader) as r, coalesce(sum(ms), 0) as ms')->first();
            DB::table('voice_works')->where('id', $w->id)->update(['listeners' => (int) $stats->r, 'listened_ms' => (int) $stats->ms, 'completions' => intdiv((int) $stats->r * 2, 3)]);
        }

        // the months that ended are closed: real earnings for the creators
        $this->accounts->closePastMonths();
        $say('ماه‌های گذشته بسته شد؛ درآمد سارا: '.number_format(intdiv($this->accounts->balance($sara->id), 10)).' تومان، امید: '.number_format(intdiv($this->accounts->balance($omid->id), 10)).' تومان');

        // a paid withdrawal and one waiting
        if (! DB::table('payout_requests')->where('user_id', $sara->id)->exists() && $this->accounts->balance($sara->id) > 3_000_000) {
            $first = (int) (intdiv($this->accounts->balance($sara->id), 3) / 100_000) * 100_000;
            $id = (string) Str::uuid();
            DB::table('payout_requests')->insert(['id' => $id, 'user_id' => $sara->id, 'amount' => $first, 'iban_last4' => '0001', 'status' => 'PAID',
                'note' => 'پیگیری ۴۵۱۲۷', 'decided_by' => $admin?->id, 'decided_at' => $now->copy()->subDays(12)->format('Y-m-d H:i:s.u'),
                'created_at' => $now->copy()->subDays(14)->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u')]);
            $entry = $this->accounts->payout($admin?->id ?? $sara->id, $sara->id, $first, 'پیگیری ۴۵۱۲۷', 'PayoutRequest', $id);
            DB::table('payout_requests')->where('id', $id)->update(['entry_id' => $entry]);
            DB::table('payout_requests')->insert(['id' => (string) Str::uuid(), 'user_id' => $sara->id, 'amount' => 2_000_000, 'iban_last4' => '0001',
                'status' => 'PENDING', 'created_at' => $now->copy()->subDay()->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u')]);
            $say('یک برداشت پرداخت‌شده و یک درخواست در انتظار برای سارا');
        }

        // the accounts people sign in with
        $reader = $this->user('demo_reader', 'کتاب‌خوان نمونه');
        $goldUser = $this->user('demo_gold', 'عضو طلایی نمونه');
        if (! $this->premium->isActive(null, $goldUser->id)) {
            $orderId = (string) Str::uuid();
            DB::table('premium_orders')->insert([
                'id' => $orderId, 'install_id' => null, 'user_id' => $goldUser->id, 'plan_id' => $planId, 'plan_name' => 'یک‌ماهه', 'days' => 30,
                'amount' => 3_000_000, 'currency' => 'IRR', 'status' => 'PAID', 'provider' => 'SANDBOX', 'provider_reference' => 'demo-'.$orderId,
                'payment_id' => 'demo', 'paid_at' => $now->format('Y-m-d H:i:s.u'), 'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            DB::table('premium_subscriptions')->insert([
                'id' => (string) Str::uuid(), 'install_id' => null, 'user_id' => $goldUser->id, 'source' => 'PURCHASE', 'order_id' => $orderId,
                'starts_at' => $now->copy()->subDays(3)->format('Y-m-d H:i:s.u'), 'ends_at' => $now->copy()->addDays(27)->format('Y-m-d H:i:s.u'),
                'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->accounts->recordPremiumSale(DB::table('premium_orders')->where('id', $orderId)->first());
            if (app()->bound('request')) {
                request()->attributes->remove('premium:-|'.$goldUser->id); // the membership was just made
            }
        }
        foreach (array_values($gold) as $i => $w) {
            if (! DB::table('voice_comments')->where('work_id', $w->id)->where('user_id', $goldUser->id)->exists()) {
                $this->community->comment($goldUser->id, $w->id, ['صدای گرم و دلنشینی دارید 👏', 'عالی بود، منتظر قسمت بعدی‌ام!', 'خیلی کاربردی و شنیدنی.'][$i % 3], 5 - ($i % 2), null);
            }
        }
        foreach (array_slice($listeners, 0, 4) as $k => $u) {
            DB::table('referrals')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'inviter_id' => $reader->id, 'invitee_id' => $u->id, 'install_id' => null,
                'status' => $k < 3 ? 'QUALIFIED' : 'PENDING', 'qualified_at' => $k < 3 ? $now->format('Y-m-d H:i:s.u') : null,
                'created_at' => $now->copy()->subDays(10 - $k)->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        }
        foreach ([$reader, $goldUser, $sara, $omid] as $i => $u) {
        }
        $say('حساب‌های ورود: demo_reader (معمولی)، demo_gold (طلایی)، demo_sara و demo_omid (سازنده)');
    }

    private function minutes(string $userId, object $work, bool $gold, int $ms, Carbon $day, string $tz): void
    {
        $local = $day->copy()->setTimezone($tz);
        $paid = $gold && $work->access === 'GOLD';
        $key = ['day' => $local->format('Y-m-d'), 'reader' => 'u:'.$userId, 'kind' => 'LISTEN', 'target_type' => 'VOICE', 'target_id' => $work->id, 'gold' => $gold];
        $now = Carbon::now()->format('Y-m-d H:i:s.u');
        DB::table('listening_minutes')->insertOrIgnore($key + [
            'id' => (string) Str::uuid(), 'month' => $local->format('Y-m'), 'user_id' => $userId, 'install_id' => null, 'creator_id' => $work->creator_id,
            'paid' => $paid, 'ms' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('listening_minutes')->where($key)->update(['ms' => DB::raw('ms + '.$ms)]);
    }

    private function plan(string $name, int $days, int $price, int $usdCents): string
    {
        return DB::table('premium_plans')->where('name', $name)->where('days', $days)->value('id')
            ?? $this->premium->createPlan(User::where('roles', 'like', '%ADMIN%')->value('id') ?? 'demo', $name, $days, $price, $usdCents)->id;
    }

    /** A short, gentle tone (a WAV the player can play) for a demo chapter. */
    private function tone(float $hz, int $seconds): string
    {
        $rate = 8000;
        $samples = '';
        for ($i = 0; $i < $rate * $seconds; $i++) {
            $t = $i / $rate;
            $env = min(1, $t * 2, ($seconds - $t) * 2) * (0.6 + 0.4 * sin(2 * M_PI * 0.5 * $t));
            $v = $env * (0.5 * sin(2 * M_PI * $hz * $t) + 0.25 * sin(2 * M_PI * $hz * 1.5 * $t));
            $samples .= pack('v', (int) (max(-1, min(1, $v)) * 9000) & 0xFFFF);
        }
        $header = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($samples));
        $path = tempnam(sys_get_temp_dir(), 'vrg').'.wav';
        file_put_contents($path, $header.$samples);

        return $path;
    }

    /** Removes earlier demo data: the demo accounts (with their recordings) and the books' money and listening records. */
    private function wipe(callable $say): void
    {
        $ids = User::where('username', 'like', 'demo_%')->pluck('id')->all();
        foreach (['listening_minutes', 'settlement_shares', 'settlements', 'journal_lines', 'journal_entries', 'payout_requests', 'referral_rewards', 'referrals', 'referral_codes'] as $t) {
            DB::table($t)->delete();
        }
        DB::table('premium_subscriptions')->whereIn('user_id', $ids)->delete();
        DB::table('premium_orders')->whereIn('user_id', $ids)->delete();
        foreach (DB::table('voice_works')->whereIn('creator_id', $ids)->pluck('id') as $workId) {
            DB::table('voice_chapters')->where('work_id', $workId)->delete();
        }
        DB::table('voice_works')->whereIn('creator_id', $ids)->delete();
        DB::table('business_profiles')->whereIn('user_id', $ids)->delete();
        DB::table('refresh_tokens')->whereIn('user_id', $ids)->delete();
        DB::table('users')->whereIn('id', $ids)->delete();
        $say('دادهٔ نمونهٔ قبلی پاک شد ('.count($ids).' حساب)');
    }
}
