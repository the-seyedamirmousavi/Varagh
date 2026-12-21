<?php

namespace App\Services\Settings;

use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * «مدل درآمد»: every number of the money side of Varagh, changeable from the panel instead of the code: the plans'
 * prices by stage, how a member's money is split, the support for creators in the first months, payouts, invitations
 * and what a creator needs before a recording can be gold-only. The defaults are in config/varagh.php; what the admin
 * saved is laid over them at the start of every request (like AppSettings), so the code keeps reading config('varagh.…').
 */
class RevenueSettings
{
    private const KEY = 'revenue';

    /**
     * The form, group by group: config path (under varagh.) => [type, label, help]. Types: int, percent (stored as a
     * whole number), toman (stored in rials), bool, decimal, month (Y-m or empty), days (a list such as "3, 1").
     */
    public const GROUPS = [
        'split' => [
            'title' => 'تقسیم پول هر مشترک',
            'fields' => [
                'accounting.creator_share_percent' => ['percent', 'سهم سازنده‌ها', 'از پول هر مشترک در هر ماه؛ باقی سهم ورق است. فقط بین سازنده‌هایی تقسیم می‌شود که همان مشترک گوش داده، به نسبت دقیقه‌ها.'],
                'accounting.low_usage_minutes' => ['int', 'حداقل مصرف ماهانهٔ مشترک (دقیقه)', 'کمتر از این: سهم سازنده‌ها از پول او به صندوق مشترک می‌رود و بین همهٔ سازنده‌ها به نسبت دقیقه‌های طلایی‌شان تقسیم می‌شود. ۰: خاموش.'],
                'accounting.max_creator_share_percent' => ['percent', 'سقف سهم یک سازنده از پول یک مشترک', 'از سهم سازنده‌های همان مشترک؛ اضافه‌اش به صندوق مشترک می‌رود. ۱۰۰: بدون سقف.'],
            ],
        ],
        'support' => [
            'title' => 'حمایت از سازنده‌ها و تسویه',
            'fields' => [
                'accounting.support_months' => ['int', 'چند ماه اول حمایت', 'از اولین ماهی که به سازنده‌ها پول رسید. ۰: بدون حمایت.'],
                'accounting.support_min_fund' => ['toman', 'حداقل صندوق سازنده‌ها در هر ماه (تومان)', 'اگر سهم سازنده‌ها کمتر بود، کسری را ورق می‌دهد (به نسبت دقیقه‌های طلایی).'],
                'accounting.support_max_per_creator' => ['toman', 'سقف کمک به هر سازنده در ماه (تومان)', 'از همان کسری که ورق می‌دهد.'],
                'accounting.support_start_month' => ['month', 'ماه شروع حمایت (اختیاری)', 'به شکل 2026-11. خالی: اولین ماهی که به سازنده‌ها پول رسید.'],
                'accounting.settle_day' => ['int', 'روز تسویهٔ ماهانه', 'حساب هر ماه این روزِ ماه بعد بسته می‌شود و سازنده‌ها می‌توانند برداشت کنند (۱ تا ۲۸).'],
                'accounting.min_payout' => ['toman', 'حداقل برداشت (تومان)', 'کمتر از این به ماه بعد منتقل می‌شود.'],
            ],
        ],
        'referral' => [
            'title' => 'طلایی رایگان با دعوت',
            'fields' => [
                'referral.invitee_days' => ['int', 'طلایی خوش‌آمد دوستِ دعوت‌شده (روز)', 'وقتی کد دعوت را وارد می‌کند. ۰: خاموش.'],
                'referral.reward_days' => ['int', 'جایزهٔ دعوت‌کننده (روز)', 'برای هر دستهٔ دوستانی که حساب شدند.'],
                'referral.every' => ['int', 'هر چند دوست یک جایزه', '۱: برای هر دوست.'],
                'referral.min_minutes' => ['int', 'دوست کی حساب می‌شود: دقیقهٔ خواندن یا شنیدن', ''],
                'referral.min_days' => ['int', '… در چند روز مختلف', ''],
                'referral.max_reward_days' => ['int', 'سقف جایزهٔ دعوت در کل عمر حساب (روز)', '۰: بدون سقف.'],
                'referral.redeem_within_days' => ['int', 'کد تا چند روز بعد از ساخت حساب وارد شود', ''],
                'referral.paid_after_members' => ['int', 'بعد از چند مشترک پرداخت‌کننده، جایزه فقط با خرید دوست', '۰: هیچ‌وقت.'],
                'referral.paid_reward_days' => ['int', 'جایزهٔ دعوت‌کننده وقتی دوست اشتراک بخرد (روز)', ''],
            ],
        ],
        'purchase' => [
            'title' => 'خرید و تمدید',
            'fields' => [
                'premium.default_plan_days' => ['int', 'پلن پیش‌فرض صفحهٔ خرید (روز)', 'مثلاً ۳۶۵ برای سالانه.'],
                'premium.price_lock' => ['bool', 'قیمت خریداران قبلی تا تمدید بی‌وقفه ثابت بماند', 'وقتی قیمت پلن بالا می‌رود، کسی که پیش از تمام شدن اشتراکش تمدید کند همان مبلغ قبلی را می‌دهد.'],
                'premium.price_lock_grace_days' => ['int', 'مهلت تمدید بعد از تمام شدن (روز)', 'تا این چند روز بعد از پایان هم قیمت قبلی می‌ماند. ۰: فقط پیش از پایان.'],
                'premium.reminder_days' => ['days', 'یادآوری تمدید (روز مانده)', 'با کاما، مثلاً 3, 1'],
            ],
        ],
        'gold' => [
            'title' => 'شرط طلایی شدن محتوای سازنده',
            'fields' => [
                'voices.gold.min_minutes' => ['int', 'حداقل محتوای منتشرشده (دقیقه)', '۰ هر شرط را خاموش می‌کند.'],
                'voices.gold.min_listeners' => ['int', 'حداقل شنوندهٔ ۳۰ روز اخیر', ''],
                'voices.gold.min_rating' => ['decimal', 'حداقل امتیاز (از ۵)', ''],
                'voices.gold.min_votes' => ['int', '… با حداقل چند رأی', ''],
                'voices.gold.min_age_days' => ['int', 'سابقه از اولین انتشار (روز)', ''],
                'voices.gold.no_copyright_reports' => ['bool', 'بدون شکایت باز حق نشر', ''],
                'voices.gold.first_review' => ['bool', 'اولین محتوای طلایی هر سازنده را خودم بررسی کنم', 'تا تأیید شما برای همه رایگان پخش می‌شود و دقیقه‌اش طلایی حساب نمی‌شود.'],
            ],
        ],
    ];

    /** @return array<string, mixed> what the admin saved (config path => value) */
    public static function stored(): array
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return [];
            }
            $raw = DB::table('app_settings')->where('key', self::KEY)->value('value');
        } catch (Throwable) {
            return []; // no database yet (first run): the configuration applies
        }

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    /** Lays the saved values over config('varagh'); called once per request. */
    public static function apply(): void
    {
        foreach (self::stored() as $path => $value) {
            if (self::known($path)) {
                config(['varagh.'.$path => $value]);
            }
        }
    }

    private static function known(string $path): bool
    {
        if (in_array($path, ['premium.price_stages', 'premium.price_stage'], true)) {
            return true;
        }
        foreach (self::GROUPS as $g) {
            if (isset($g['fields'][$path])) {
                return true;
            }
        }

        return false;
    }

    /** Every field's value in force, as the form shows it (toman for rials, "3, 1" for lists). */
    public static function formValues(): array
    {
        $out = [];
        foreach (self::GROUPS as $g) {
            foreach ($g['fields'] as $path => [$type]) {
                $v = config('varagh.'.$path);
                $out[$path] = match ($type) {
                    'toman' => intdiv((int) $v, 10),
                    'days' => implode(', ', array_map('intval', (array) $v)),
                    'bool' => (bool) $v,
                    'decimal' => (float) $v,
                    'month' => (string) $v,
                    default => (int) $v,
                };
            }
        }

        return $out;
    }

    /** The price stages in force: code => [name, prices (days => toman)]. */
    public static function stages(): array
    {
        return array_map(fn ($s) => ['name' => (string) ($s['name'] ?? ''), 'prices' => array_map('intval', (array) ($s['prices'] ?? []))],
            (array) config('varagh.premium.price_stages', []));
    }

    /**
     * Saves the form ([$input]: config path with dots as "__" => the typed value), checks every number and records
     * it in the audit log. Returns the saved values.
     */
    public static function save(string $adminId, array $input): array
    {
        $stored = self::stored();
        $errors = [];
        foreach (self::GROUPS as $g) {
            foreach ($g['fields'] as $path => [$type, $label]) {
                $raw = $input[str_replace('.', '__', $path)] ?? null;
                if ($type === 'bool') {
                    $stored[$path] = filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                    continue;
                }
                $raw = trim(self::latinDigits((string) $raw));
                try {
                    $stored[$path] = self::parse($type, $path, $raw);
                } catch (\InvalidArgumentException $e) {
                    $errors[] = "«{$label}»: ".$e->getMessage();
                }
            }
        }
        if ($errors !== []) {
            throw ApiException::invalid('INVALID_SETTINGS', implode(' ', $errors));
        }
        self::write($stored);
        app(AuditService::class)->admin($adminId, 'REVENUE_SETTINGS_SAVED', 'AppSettings', self::KEY, null);

        return $stored;
    }

    /**
     * The plans' prices by stage ([$prices]: stage => days => toman) and the stage in force, written into the active
     * plans of those lengths (a missing plan of that length is made). Members who renew in time keep their price.
     */
    public static function savePrices(string $adminId, string $stage, array $prices): void
    {
        $stages = self::stages();
        foreach ($stages as $code => &$s) {
            foreach ($s['prices'] as $days => $old) {
                $v = (int) self::latinDigits((string) ($prices[$code][$days] ?? $old));
                if ($v < 1000) {
                    throw ApiException::invalid('INVALID_PRICE', 'هر قیمت دست‌کم ۱٬۰۰۰ تومان است ('.$s['name'].'، '.$days.' روز).');
                }
                $s['prices'][$days] = $v;
            }
        }
        unset($s);
        if (! isset($stages[$stage])) {
            throw ApiException::invalid('INVALID_STAGE', 'یک مرحلهٔ قیمت را انتخاب کنید.');
        }
        $stored = self::stored();
        $stored['premium.price_stages'] = $stages;
        $stored['premium.price_stage'] = $stage;
        DB::transaction(function () use ($stored, $stages, $stage) {
            self::write($stored);
            $now = Carbon::now()->format('Y-m-d H:i:s.u');
            $names = [30 => 'یک‌ماهه', 90 => 'سه‌ماهه', 180 => 'شش‌ماهه', 365 => 'یک‌ساله'];
            foreach ($stages[$stage]['prices'] as $days => $toman) {
                $id = DB::table('premium_plans')->where('days', $days)->orderByDesc('active')->value('id');
                if ($id === null) {
                    DB::table('premium_plans')->insert([
                        'id' => (string) Str::uuid(), 'name' => $names[$days] ?? $days.' روزه', 'days' => $days, 'price_amount' => $toman * 10,
                        'price_currency' => 'IRR', 'price_usd_cents' => null, 'active' => true, 'sort' => $days, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                } else {
                    DB::table('premium_plans')->where('id', $id)->update(['price_amount' => $toman * 10, 'active' => true, 'updated_at' => $now]);
                }
            }
        });
        app(AuditService::class)->admin($adminId, 'PREMIUM_PRICES_SET', 'AppSettings', self::KEY, $stages[$stage]['name']);
    }

    private static function write(array $stored): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($stored, JSON_UNESCAPED_UNICODE), 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
        self::apply();
    }

    private static function parse(string $type, string $path, string $raw): mixed
    {
        $whole = function (string $raw, int $min, int $max): int {
            if (! preg_match('/^\d+$/', str_replace([',', '٬'], '', $raw))) {
                throw new \InvalidArgumentException('یک عدد صحیح بنویسید.');
            }
            $n = (int) str_replace([',', '٬'], '', $raw);
            if ($n < $min || $n > $max) {
                throw new \InvalidArgumentException("بین {$min} و {$max}.");
            }

            return $n;
        };

        return match ($type) {
            'percent' => $whole($raw, 0, 100),
            'toman' => $whole($raw, 0, 1_000_000_000) * 10,
            'decimal' => is_numeric($raw) && (float) $raw >= 0 && (float) $raw <= 5 ? round((float) $raw, 2) : throw new \InvalidArgumentException('عددی بین ۰ و ۵.'),
            'month' => $raw === '' || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $raw) ? $raw : throw new \InvalidArgumentException('به شکل 2026-11 یا خالی.'),
            'days' => array_values(array_unique(array_map(fn ($d) => $whole(trim($d), 1, 60), array_filter(preg_split('/[,،\s]+/u', $raw) ?: [], fn ($d) => trim($d) !== '')))),
            default => $whole($raw, $path === 'accounting.settle_day' || $path === 'referral.every' ? 1 : 0, $path === 'accounting.settle_day' ? 28 : 100_000),
        };
    }

    private static function latinDigits(string $s): string
    {
        return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }
}
