<?php

namespace App\Services\Identity;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PhoneNumbers;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsSender;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sign-in by mobile number: a short code is sent by SMS and exchanged for a session. The same number
 * always maps to the same account, which is created on first use.
 *
 * Abuse controls: a resend cooldown, a daily cap per number, a few attempts per code, short code
 * lifetime, codes stored only as HMACs, constant-time comparison, and the per-client rate limit that
 * already guards every /auth endpoint. Failed attempts are counted even though the request fails, which
 * is what makes guessing infeasible.
 */
class PhoneAuthService
{
    public function __construct(
        private readonly AccountFactory $accounts,
        private readonly AuthService $authService,
        private readonly SmsSender $sms,
        private readonly AuditService $audit,
    ) {
    }

    public function requestCode(string $rawPhone, ?string $clientIp): void
    {
        $this->requireEnabled();
        $phone = $this->requirePhone($rawPhone);
        $now = Carbon::now();
        $config = config('varagh.auth.sms');

        $last = OtpChallenge::where('phone', $phone)->orderByDesc('created_at')->first();
        if ($last !== null && $last->created_at->copy()->addSeconds($config['resend_cooldown_seconds'])->isAfter($now)) {
            $wait = $now->diffInSeconds($last->created_at->copy()->addSeconds($config['resend_cooldown_seconds'])) + 1;
            throw ApiException::tooMany('OTP_TOO_SOON', 'Wait '.(int) $wait.' seconds before asking for another code');
        }
        $since = $now->copy()->subHours(24)->format('Y-m-d H:i:s.u');
        if (OtpChallenge::where('phone', $phone)->where('created_at', '>', $since)->count() >= $config['daily_limit_per_phone']) {
            throw ApiException::tooMany('OTP_DAILY_LIMIT', 'Too many codes were requested for this number today');
        }

        $code = $this->generateCode((int) $config['code_length']);
        $challenge = OtpChallenge::create([
            'phone' => $phone,
            'code_hash' => $this->hash($phone, $code),
            'created_at' => $now,
            'expires_at' => $now->copy()->addSeconds($config['code_ttl_seconds']),
            'client_ip' => $clientIp === null ? null : mb_substr($clientIp, 0, 64),
        ]);
        try {
            $this->sms->sendCode($phone, $code);
        } catch (SmsException $e) {
            $challenge->delete(); // an undelivered code must not start the cooldown
            Log::warning('Could not deliver a sign-in code to '.PhoneNumbers::masked($phone).': '.$e->getMessage());
            throw new ApiException(502, 'SMS_UNAVAILABLE', 'The code could not be sent, try again shortly');
        }
    }

    public function verify(string $rawPhone, string $code, ?string $userAgent): array
    {
        $this->requireEnabled();
        $phone = $this->requirePhone($rawPhone);
        $config = config('varagh.auth.sms');

        // Attempts are counted in a transaction of their own, so a wrong guess is recorded even though
        // the request then fails.
        $outcome = DB::transaction(function () use ($phone, $code, $config) {
            $now = Carbon::now();
            $challenge = OtpChallenge::where('phone', $phone)->whereNull('consumed_at')
                ->where('expires_at', '>', $now->format('Y-m-d H:i:s.u'))
                ->orderByDesc('created_at')->lockForUpdate()->first();
            if ($challenge === null) {
                return 'invalid';
            }
            $challenge->attempts = $challenge->attempts + 1;
            if ($challenge->attempts > $config['max_attempts']) {
                $challenge->consumed_at = $now; // this code is burned; a new one must be requested
                $challenge->save();

                return 'too_many';
            }
            if (! hash_equals($challenge->code_hash, $this->hash($phone, $code))) {
                $challenge->save();

                return 'invalid';
            }
            $challenge->consumed_at = $now;
            $challenge->save();

            return 'ok';
        });
        if ($outcome === 'too_many') {
            throw ApiException::tooMany('OTP_TOO_MANY_ATTEMPTS', 'Too many wrong codes, request a new one');
        }
        if ($outcome !== 'ok') {
            throw $this->invalidCode();
        }

        return DB::transaction(function () use ($phone, $userAgent) {
            $user = User::where('phone', $phone)->first();
            if ($user === null) {
                $user = $this->accounts->create($phone, null, null);
                $this->audit->user($user->id, 'USER_REGISTERED_PHONE', 'User', $user->id, PhoneNumbers::masked($phone));
            } elseif (! $user->enabled) {
                $user->assertAccountEnabled();
            }
            $this->audit->user($user->id, 'USER_LOGIN_PHONE', 'User', $user->id);

            return $this->authService->issueFor($user, $userAgent);
        });
    }

    /** Spent and expired challenges are only useful for the rate limits, which look back one day. */
    public function purge(): int
    {
        return OtpChallenge::where('created_at', '<', Carbon::now()->subDays(2)->format('Y-m-d H:i:s.u'))->delete();
    }

    private function requireEnabled(): void
    {
        if (! config('varagh.auth.phone_login_enabled')) {
            throw ApiException::notFound('LOGIN_METHOD_DISABLED', 'Sign-in with a phone number is not available');
        }
    }

    private function requirePhone(string $raw): string
    {
        return PhoneNumbers::normalize($raw) ?? throw ApiException::invalid('INVALID_PHONE', 'Enter a valid mobile number');
    }

    private function invalidCode(): ApiException
    {
        return ApiException::unauthorized('INVALID_CODE', 'The code is wrong or has expired');
    }

    private function generateCode(int $length): string
    {
        $digits = min(max($length, 4), 8);

        return str_pad((string) random_int(0, (10 ** $digits) - 1), $digits, '0', STR_PAD_LEFT);
    }

    private function hash(string $phone, string $code): string
    {
        $pepper = (string) config('varagh.auth.sms.pepper');
        if ($pepper === '') { // development: derived from APP_KEY so it survives separate requests
            $pepper = hash('sha256', 'varagh-otp|'.config('app.key'));
        }

        return hash_hmac('sha256', $phone.':'.$code, $pepper);
    }
}
