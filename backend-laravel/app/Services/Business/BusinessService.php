<?php

namespace App\Services\Business;

use App\Models\User;
use App\Services\AuditService;
use App\Support\ApiException;
use App\Support\PublicUrls;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Business mode («حالت کسب‌وکار»): what a reader switches on in the app's settings to publish recordings. It gives a
 * fuller public profile (what they do, links, their city), a checklist that shows how complete it is, and
 * a bank account (IBAN, «شبا») for payouts, kept encrypted and shown only as its last four digits.
 */
class BusinessService
{
    public const KINDS = ['NARRATOR', 'PODCASTER', 'AUTHOR', 'PUBLISHER', 'TEACHER', 'OTHER'];

    public const KIND_NAMES = [
        'NARRATOR' => ['گوینده', 'Narrator'], 'PODCASTER' => ['پادکستر', 'Podcaster'], 'AUTHOR' => ['نویسنده', 'Author'],
        'PUBLISHER' => ['ناشر', 'Publisher'], 'TEACHER' => ['مدرس', 'Teacher'], 'OTHER' => ['سازنده', 'Creator'],
    ];

    public function __construct(private readonly AuditService $audit)
    {
    }

    public function isEnabled(?string $userId): bool
    {
        return $userId !== null && (bool) $this->row($userId)->enabled;
    }

    private function row(string $userId): object
    {
        $now = Carbon::now()->format('Y-m-d H:i:s.u');
        DB::table('business_profiles')->insertOrIgnore(['user_id' => $userId, 'enabled' => true, 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('business_profiles')->where('user_id', $userId)->first();
    }

    /** The creator's own view: every field, the payout account (masked) and the checklist. */
    public function get(string $userId): array
    {
        $user = User::find($userId) ?? throw ApiException::unauthorized('UNAUTHORIZED', 'Account not found');
        $b = $this->row($userId);
        $checklist = $this->checklist($b, $user);

        return [
            'enabled' => (bool) $b->enabled,
            'kind' => $b->kind,
            'brandName' => $b->brand_name,
            'headline' => $b->headline,
            'about' => $b->about ?? '',
            'categories' => $b->categories === '' ? [] : explode(',', $b->categories),
            'city' => $b->city,
            'website' => $b->website,
            'instagram' => $b->instagram,
            'telegram' => $b->telegram,
            'youtube' => $b->youtube,
            'contactEmail' => $b->contact_email,
            'payoutName' => $b->payout_name,
            'ibanLast4' => $b->iban_last4,
            'verified' => (bool) $b->verified,
            'checklist' => $checklist,
            'completeness' => (int) round(100 * count(array_filter($checklist)) / count($checklist)),
            'dashboardUrl' => PublicUrls::base().'/dashboard',
        ];
    }

    /** What makes a business profile complete; the app and the dashboard show it as a list to finish. */
    private function checklist(object $b, User $user): array
    {
        return [
            'avatar' => $user->avatar_key !== null,
            'categories' => $b->categories !== '',
            'contact' => $b->website !== '' || $b->instagram !== '' || $b->telegram !== '' || $b->youtube !== '' || $b->contact_email !== '',
            'payout' => $b->iban_last4 !== null && $b->payout_name !== '',
        ];
    }

    /** Switches business mode on (the profile becomes public: listeners see the creator) or off. */
    public function setEnabled(string $userId, bool $enabled): array
    {
        $this->row($userId);
        DB::table('business_profiles')->where('user_id', $userId)->update([
            'enabled' => true, 'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
            'enabled_at' => DB::raw("coalesce(enabled_at, '".Carbon::now()->format('Y-m-d H:i:s.u')."')"),
        ]);
        User::whereKey($userId)->update(['is_public' => true]);
        $this->audit->user($userId, 'BUSINESS_ENABLED', 'User', $userId);

        return $this->get($userId);
    }

    /** Applies the fields present in [$in]. */
    public function update(string $userId, array $in): array
    {
        $this->row($userId);
        $set = [];
        $text = function (string $key, string $column, int $max) use ($in, &$set) {
            if (array_key_exists($key, $in)) {
                $v = trim((string) $in[$key]);
                if (mb_strlen($v) > $max) {
                    throw ApiException::invalid('TOO_LONG', "{$key} is at most {$max} characters");
                }
                $set[$column] = $v;
            }
        };
        $text('brandName', 'brand_name', 60);
        $text('headline', 'headline', 100);
        $text('city', 'city', 60);
        if (array_key_exists('about', $in)) {
            $v = trim((string) $in['about']);
            if (mb_strlen($v) > 1000) {
                throw ApiException::invalid('TOO_LONG', 'about is at most 1000 characters');
            }
            $set['about'] = $v === '' ? null : $v;
        }
        if (array_key_exists('kind', $in)) {
            $kind = strtoupper((string) $in['kind']);
            if (! in_array($kind, self::KINDS, true)) {
                throw ApiException::invalid('INVALID_KIND', 'kind must be one of '.implode(', ', self::KINDS));
            }
            $set['kind'] = $kind;
        }
        if (array_key_exists('categories', $in)) {
            $slugs = array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), (array) $in['categories']))));
            if (count($slugs) > 5 || DB::table('voice_categories')->whereIn('slug', $slugs)->count() !== count($slugs)) {
                throw ApiException::invalid('INVALID_CATEGORIES', 'Up to five known categories');
            }
            $set['categories'] = implode(',', $slugs);
        }
        if (array_key_exists('website', $in)) {
            $v = trim((string) $in['website']);
            if ($v !== '' && ! preg_match('~^https?://[^\s]{3,190}$~i', $v)) {
                throw ApiException::invalid('INVALID_WEBSITE', 'A web address starting with https://');
            }
            $set['website'] = $v;
        }
        foreach (['instagram' => 60, 'telegram' => 60, 'youtube' => 120] as $key => $max) {
            if (array_key_exists($key, $in)) {
                $v = ltrim(trim((string) $in[$key]), '@');
                if ($v !== '' && ! preg_match('/^[A-Za-z0-9_.\-]{2,'.$max.'}$/', $v)) {
                    throw ApiException::invalid('INVALID_HANDLE', "{$key}: a handle such as varagh_app");
                }
                $set[$key] = $v;
            }
        }
        if (array_key_exists('contactEmail', $in)) {
            $v = trim((string) $in['contactEmail']);
            if ($v !== '' && ! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                throw ApiException::invalid('INVALID_EMAIL', 'A valid email address');
            }
            $set['contact_email'] = $v;
        }
        if ($set !== []) {
            DB::table('business_profiles')->where('user_id', $userId)->update($set + ['updated_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);
        }

        return $this->get($userId);
    }

    /** The bank account payouts go to: an Iranian IBAN («شبا», IR + 24 digits) and the holder's name. */
    public function setPayout(string $userId, string $iban, string $name): array
    {
        $iban = self::normalizeIban($iban);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ApiException::invalid('INVALID_NAME', "The account holder's name, up to 80 characters");
        }
        $this->row($userId);
        DB::table('business_profiles')->where('user_id', $userId)->update([
            'iban_encrypted' => Crypt::encryptString($iban), 'iban_last4' => substr($iban, -4), 'payout_name' => $name,
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);
        $this->audit->user($userId, 'PAYOUT_ACCOUNT_SET', 'User', $userId, 'iban=…'.substr($iban, -4));

        return $this->get($userId);
    }

    public static function normalizeIban(string $iban): string
    {
        $persian = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];
        $iban = strtoupper(preg_replace('/[\s\-]/u', '', strtr($iban, $persian)));
        if (preg_match('/^\d{24}$/', $iban)) {
            $iban = 'IR'.$iban;
        }
        if (! preg_match('/^IR\d{24}$/', $iban) || ! self::ibanChecksumOk($iban)) {
            throw ApiException::invalid('INVALID_IBAN', 'A Sheba number: IR and 24 digits');
        }

        return $iban;
    }

    /** ISO 13616: move the first four characters to the end, letters to numbers, the remainder mod 97 is 1. */
    private static function ibanChecksumOk(string $iban): bool
    {
        $moved = substr($iban, 4).substr($iban, 0, 4);
        $digits = preg_replace_callback('/[A-Z]/', fn ($m) => (string) (ord($m[0]) - 55), $moved);
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) (($rest.$chunk) % 97);
        }

        return $rest === 1;
    }

    /** For the admin who sends the money. */
    public function iban(string $userId): ?string
    {
        $enc = DB::table('business_profiles')->where('user_id', $userId)->value('iban_encrypted');

        return $enc === null ? null : Crypt::decryptString($enc);
    }

    /** What listeners see on a creator's page (only when business mode is on). */
    public function publicCard(string $userId, bool $en = false): ?array
    {
        $b = DB::table('business_profiles')->where('user_id', $userId)->where('enabled', true)->first();
        if ($b === null) {
            return null;
        }

        return array_filter([
            'kind' => $b->kind, 'kindName' => self::KIND_NAMES[$b->kind][$en ? 1 : 0] ?? null,
            'brandName' => $b->brand_name, 'headline' => $b->headline, 'about' => $b->about, 'city' => $b->city,
            'website' => $b->website, 'instagram' => $b->instagram, 'telegram' => $b->telegram, 'youtube' => $b->youtube,
            'contactEmail' => $b->contact_email, 'verified' => (bool) $b->verified ?: null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ---------------------------------------------------------------- the web dashboard's sign-in

    /** A link that signs the creator in to the web dashboard once, for ten minutes. */
    public function dashboardLink(string $userId): array
    {
        $token = Str::random(48);
        DB::table('dashboard_tokens')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'token_hash' => hash('sha256', $token),
            'expires_at' => Carbon::now()->addMinutes(10)->format('Y-m-d H:i:s.u'), 'created_at' => Carbon::now()->format('Y-m-d H:i:s.u'),
        ]);

        return ['url' => PublicUrls::base().'/dashboard/login/'.$token, 'expiresInSeconds' => 600];
    }

    /** The user a dashboard link belongs to, if it is fresh and unused (it is used up now). */
    public function consumeDashboardToken(string $token): ?string
    {
        $row = DB::table('dashboard_tokens')->where('token_hash', hash('sha256', $token))->whereNull('used_at')
            ->where('expires_at', '>', Carbon::now()->format('Y-m-d H:i:s.u'))->first();
        if ($row === null) {
            return null;
        }
        $used = DB::table('dashboard_tokens')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => Carbon::now()->format('Y-m-d H:i:s.u')]);

        return $used === 1 ? $row->user_id : null;
    }
}
