<?php

namespace App\Services\Commerce;

use App\Models\PremiumOrder;
use App\Models\PremiumPlan;
use App\Models\PremiumSubscription;
use App\Services\AuditService;
use App\Services\Commerce\Payment\PaymentProvider;
use App\Services\Commerce\Payment\PaymentProviders;
use App\Services\Commerce\Payment\ProviderException;
use App\Services\Commerce\Payment\SepGateway;
use App\Services\Commerce\Payment\SepReservation;
use App\Support\ApiException;
use App\Support\PublicUrls;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The gold membership ("اشتراک طلایی"). While a reader has one, every book of the store is free for them
 * (every gold book opens for them, and their minutes on gold content are gold views) and the app's profile shows they are a member.
 *
 * A reader is an installation of the app (X-Install-Id; this version has no accounts) or an account. Membership
 * comes from buying a plan (by bank card or in crypto), an admin granting it, a welcome gift, or inviting friends. Stretches add up:
 * a new month starts when the current one ends.
 */
class PremiumService
{
    public function __construct(
        private readonly PaymentProviders $providers,
        private readonly AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- status

    /** True while this reader is a member. */
    public function publicGoldUntil(string $userId): ?int
    {
        $status = $this->status(null, $userId);
        if (! $status['active']) {
            return null;
        }

        return $status['endsAt'] === null ? 253402300799000 : $status['endsAt']->getTimestamp() * 1000;
    }

    public function isActive(?string $installId, ?string $userId): bool
    {
        return $this->status($installId, $userId)['active'];
    }

    /**
     * The membership of this reader: active, since when (the start of the current unbroken run), until when (null:
     * for ever) and how it came.
     *
     * @return array{active: bool, since: ?Carbon, endsAt: ?Carbon, lifetime: bool, source: ?string}
     */
    public function status(?string $installId, ?string $userId): array
    {
        // once per request (this service may outlive one: controllers are kept between requests)
        $memo = app()->bound('request') ? request()->attributes : null;
        $key = 'premium:'.($installId ?? '-').'|'.($userId ?? '-');
        if ($memo?->has($key)) {
            return $memo->get($key);
        }
        $remember = function (array $status) use ($memo, $key) {
            $memo?->set($key, $status);

            return $status;
        };
        $none = ['active' => false, 'since' => null, 'endsAt' => null, 'lifetime' => false, 'source' => null];
        // Gold belongs to accounts: a reader who is not signed in is never a member (the app invites them to sign in).
        if ($userId === null) {
            return $remember($none);
        }
        if ($installId !== null) {
            $this->claim($installId, $userId);
        }
        $now = Carbon::now();
        $rows = $this->ofReader(PremiumSubscription::query(), $installId, $userId)
            ->whereNull('revoked_at')->orderBy('starts_at')->get();
        $active = $rows->filter(fn (PremiumSubscription $s) => $s->isActive($now));
        if ($active->isEmpty()) {
            return $remember($none);
        }
        // The run goes on while the next stretch starts before the current end, and back while one led into it.
        [$end, $lifetime, $since] = [$now->copy(), false, $now->copy()];
        do {
            $changed = false;
            foreach ($rows as $s) {
                if ($s->starts_at->isAfter($end)) {
                    continue;
                }
                if ($s->ends_at === null) {
                    $lifetime = true;
                } elseif ($s->ends_at->isAfter($end)) {
                    [$end, $changed] = [$s->ends_at->copy(), true];
                }
            }
        } while ($changed);
        do {
            $changed = false;
            foreach ($rows as $s) {
                if ($s->starts_at->isBefore($since) && ($s->ends_at === null || ! $s->ends_at->isBefore($since))) {
                    [$since, $changed] = [$s->starts_at->copy(), true];
                }
            }
        } while ($changed);

        return $remember([
            'active' => true, 'since' => $since, 'endsAt' => $lifetime ? null : $end, 'lifetime' => $lifetime,
            'source' => $active->sortByDesc('starts_at')->first()->source,
        ]);
    }

    /** The status as the app receives it (times in epoch milliseconds). */
    public function statusDto(?string $installId, ?string $userId): array
    {
        $s = $this->status($installId, $userId);

        $ends = $s['active'] && ! $s['lifetime'] ? $s['endsAt'] : null;

        return Util::compact([
            'active' => $s['active'], 'lifetime' => $s['lifetime'], 'source' => $s['source'],
            'since' => Util::ms($s['since']), 'endsAt' => Util::ms($s['endsAt']),
            // the days before the end on which the app reminds the member to renew (config varagh.premium.reminder_days)
            'reminderDays' => $ends === null ? null : array_values(array_map('intval', (array) config('varagh.premium.reminder_days', []))),
        ]);
    }

    /** Where a new stretch for this reader begins: now, or when the membership they have ends. */
    private function nextStart(?string $installId, ?string $userId): ?Carbon
    {
        $s = $this->status($installId, $userId);
        if ($s['active'] && $s['lifetime']) {
            return null;
        }

        return $s['active'] ? $s['endsAt']->copy() : Carbon::now();
    }

    private function add(?string $installId, ?string $userId, ?int $days, string $source, array $extra): PremiumSubscription
    {
        // a phone that already belongs to an account (someone claimed its gold): the new stretch is that account's
        $userId ??= $installId === null ? null : $this->ownerOf($installId);
        $start = $this->nextStart($installId, $userId) ?? Carbon::now(); // a lifetime member stays one
        $sub = PremiumSubscription::create([
            'install_id' => $installId, 'user_id' => $userId, 'source' => $source, 'starts_at' => $start,
            'ends_at' => $days === null ? null : $start->copy()->addDays($days),
        ] + $extra);
        $this->forget();

        return $sub;
    }

    // ---------------------------------------------------------------- admin

    /** Makes an installation (or an account) a member for [$days] (null: for ever). */
    public function grant(string $adminId, ?string $installId, ?string $userId, ?int $days, ?string $note): PremiumSubscription
    {
        if ($installId !== null && ! Str::isUuid($installId)) {
            throw ApiException::invalid('INVALID_INSTALL', 'The installation id is a UUID such as 3f2b…');
        }
        if ($installId === null && $userId === null) {
            throw ApiException::invalid('INVALID_INSTALL', 'Choose an installation');
        }
        if ($days !== null && ($days < 1 || $days > 36500)) {
            throw ApiException::invalid('INVALID_DAYS', 'days must be between 1 and 36500 (or empty for ever)');
        }
        $installId = $installId === null ? null : strtolower($installId);
        $sub = $this->add($installId, $userId, $days, 'ADMIN', ['note' => $note, 'created_by' => $adminId]);
        $this->audit->admin($adminId, 'PREMIUM_GRANTED', 'PremiumSubscription', $sub->id,
            ($userId !== null ? "user={$userId}" : "install={$installId}").' days='.($days ?? 'forever'));

        return $sub;
    }

    /** A welcome gift (see PremiumGiftService): [$days] of gold for this installation. */
    public function giveGift(string $installId, int $days, string $giftId, string $name): PremiumSubscription
    {
        return $this->add($installId, null, $days, 'GIFT', ['gift_id' => $giftId, 'note' => $name]);
    }

    /** Readers whose paid membership is running now (accounts, or phones without one). */
    public function paidMembers(): int
    {
        $now = Carbon::now()->utc()->format('Y-m-d H:i:s.u');

        return DB::table('premium_subscriptions')->where('source', 'PURCHASE')->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->get(['user_id', 'install_id'])->map(fn ($s) => $s->user_id ?? $s->install_id)->unique()->count();
    }

    /** Gold for bringing friends (see ReferralService): [$days] for this account, after what it has. */
    public function giveReferralReward(string $userId, int $days, string $note): PremiumSubscription
    {
        return $this->add(null, $userId, $days, 'REFERRAL', ['note' => mb_substr($note, 0, 200)]);
    }

    public function revoke(string $adminId, string $subscriptionId): void
    {
        $s = PremiumSubscription::find($subscriptionId) ?? throw ApiException::notFound('SUBSCRIPTION_NOT_FOUND', 'Not found');
        if ($s->revoked_at === null) {
            $s->update(['revoked_at' => Carbon::now()]);
            $this->forget();
            $this->audit->admin($adminId, 'PREMIUM_REVOKED', 'PremiumSubscription', $s->id);
        }
    }

    /** Members, newest first, with whether each stretch is running now. */
    /**
     * Memberships for the panel, newest first: the running ones (and those waiting their turn) unless [$all], only
     * [$userId]'s when given. Each row says who it is for in words: the account's name, username and phone, or the
     * phone model when nobody has signed in on that phone yet.
     */
    public function subscriptions(int $limit = 200, bool $all = false, ?string $userId = null): array
    {
        $now = Carbon::now()->format('Y-m-d H:i:s.u');
        $rows = PremiumSubscription::query()
            ->when(! $all, fn ($q) => $q->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now)))
            ->when($userId !== null, fn ($q) => $this->ofReader($q, null, $userId))
            ->orderByDesc('created_at')->limit($limit)->get();
        $users = \App\Models\User::whereIn('id', $rows->pluck('user_id')->filter()->unique()->values())->get()->keyBy('id');
        $devices = DB::table('analytics_installs')->whereIn('install_id', $rows->pluck('install_id')->filter()->unique()->values())
            ->pluck('device_model', 'install_id');

        return $rows->map(function (PremiumSubscription $s) use ($users, $devices) {
            $u = $s->user_id === null ? null : $users[$s->user_id] ?? null;

            return [
                'id' => $s->id, 'installId' => $s->install_id, 'userId' => $s->user_id, 'source' => $s->source, 'note' => $s->note,
                'startsAt' => $s->starts_at, 'endsAt' => $s->ends_at, 'revokedAt' => $s->revoked_at, 'active' => $s->isActive(),
                'name' => $u ? ($u->display_name ?: $u->username) : null, 'username' => $u?->username,
                'phone' => $u?->phone === null ? null : \App\Services\PhoneNumbers::masked($u->phone), 'email' => $u?->email,
                'device' => $s->install_id === null ? null : ($devices[$s->install_id] ?? null),
            ];
        })->all();
    }

    /** How many installations and accounts are members right now. */
    public function activeCount(): int
    {
        $now = Carbon::now()->format('Y-m-d H:i:s.u');

        return PremiumSubscription::whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->get(['install_id', 'user_id'])->map(fn ($s) => $s->user_id ?? $s->install_id)->unique()->count();
    }

    // ---------------------------------------------------------------- plans and purchase

    /**
     * Plans a reader can buy, cheapest first. "price" is in rials (bank card); "priceUsd" in US cents (crypto),
     * absent when the plan cannot be paid in crypto. For a member who keeps an older, lower price ([$userId], see
     * lockedPrice), "price" is what they will pay and "regularPrice" today's price, so the purchase page shows the
     * amount the gateway will ask for.
     */
    public function plans(bool $includeInactive = false, ?string $userId = null): array
    {
        $default = (int) config('varagh.premium.default_plan_days', 365);

        return PremiumPlan::query()->when(! $includeInactive, fn ($q) => $q->where('active', true))
            ->orderBy('sort')->orderBy('price_amount')->get()->map(fn (PremiumPlan $p) => Util::compact([
                'id' => $p->id, 'name' => $p->name, 'days' => $p->days, 'active' => $includeInactive ? $p->active : null,
                // the plan the purchase page opens on
                'recommended' => $p->days === $default ? true : null,
                'price' => ['amount' => ($kept = $userId === null ? null : $this->lockedPrice($userId, $p)) ?? $p->price_amount, 'currency' => $p->price_currency],
                'regularPrice' => $kept === null ? null : ['amount' => $p->price_amount, 'currency' => $p->price_currency],
                'priceUsd' => $p->price_usd_cents === null || (! $includeInactive && ! self::cryptoVisible()) ? null : ['amount' => $p->price_usd_cents, 'currency' => 'USD'],
            ]))->all();
    }

    /** How a reader can pay right now: CARD and/or CRYPTO (empty while buying is switched off). */
    public function paymentMethods(): array
    {
        $sep = app(SepGateway::class)->enabled();
        if (! (bool) config('varagh.premium.purchase_enabled')) {
            return $sep ? [PaymentProvider::CARD] : [];
        }

        $methods = array_merge(($sep || self::cardEnabled()) ? [PaymentProvider::CARD] : [], self::cryptoVisible() ? [PaymentProvider::CRYPTO] : []);

        return array_values(array_filter($methods, fn ($m) => ($sep && $m === PaymentProvider::CARD) || $this->providers->forMethod($m) !== null));
    }

    /** The bank gateway is offered unless the admin switched it off (config varagh.premium.card_enabled). */
    public static function cardEnabled(): bool
    {
        return (bool) config('varagh.premium.card_enabled', true);
    }

    /** Dollars and crypto are offered only when config varagh.premium.crypto_visible is on (readers are in Iran). */
    public static function cryptoVisible(): bool
    {
        return (bool) config('varagh.premium.crypto_visible');
    }

    /** [$priceUsdCents]: the crypto price in US cents (null: the plan cannot be paid in crypto). */
    public function createPlan(string $adminId, string $name, ?int $days, int $price, ?int $priceUsdCents = null): PremiumPlan
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ApiException::invalid('INVALID_NAME', 'A name of up to 80 characters');
        }
        if ($days !== null && ($days < 1 || $days > 36500)) {
            throw ApiException::invalid('INVALID_DAYS', 'days must be between 1 and 36500 (or empty for ever)');
        }
        if ($price < 1 || ($priceUsdCents !== null && $priceUsdCents < 1)) {
            throw ApiException::invalid('INVALID_PRICE', 'The price must be more than zero');
        }
        $plan = PremiumPlan::create([
            'name' => $name, 'days' => $days, 'price_amount' => $price, 'price_currency' => 'IRR', 'price_usd_cents' => $priceUsdCents,
            'active' => true, 'sort' => 0,
        ]);
        $this->audit->admin($adminId, 'PREMIUM_PLAN_CREATED', 'PremiumPlan', $plan->id, "{$name} days=".($days ?? 'forever')." price={$price}");

        return $plan;
    }

    public function setPlanActive(string $adminId, string $id, bool $active): void
    {
        $p = PremiumPlan::find($id) ?? throw ApiException::notFound('PLAN_NOT_FOUND', 'Plan not found');
        $p->update(['active' => $active]);
        $this->audit->admin($adminId, $active ? 'PREMIUM_PLAN_ENABLED' : 'PREMIUM_PLAN_DISABLED', 'PremiumPlan', $p->id);
    }

    public function purchaseEnabled(): bool
    {
        return $this->paymentMethods() !== [];
    }

    /**
     * Starts paying for [$planId] by [$method] (CARD: rials at the bank gateway; CRYPTO: dollars at the crypto
     * gateway): an order with the plan's price copied in, and a gateway session.
     *
     * @return array{orderId: string, paymentUrl: string, provider: string, method: string}
     */
    public function startPurchase(?string $installId, ?string $userId, string $planId, string $method = PaymentProvider::CARD): array
    {
        $methods = $this->paymentMethods();
        if (! (bool) config('varagh.premium.purchase_enabled') && ! app(SepGateway::class)->enabled()) {
            throw ApiException::forbidden('PURCHASE_DISABLED', 'Buying premium is not open yet');
        }
        if ($userId === null) {
            throw ApiException::unauthorized('SIGN_IN_REQUIRED', 'Sign in to become a gold member');
        }
        $plan = Str::isUuid($planId) ? PremiumPlan::where('id', $planId)->where('active', true)->first() : null;
        if ($plan === null) {
            throw ApiException::notFound('PLAN_NOT_FOUND', 'Plan not found');
        }
        $method = strtoupper($method);
        if (! in_array($method, [PaymentProvider::CARD, PaymentProvider::CRYPTO], true)) {
            throw ApiException::invalid('INVALID_METHOD', 'method must be CARD or CRYPTO');
        }
        if (! in_array($method, $methods, true)) {
            throw ApiException::invalid('PAYMENT_PROVIDER_UNAVAILABLE', 'This payment method is not available');
        }
        $sep = app(SepGateway::class);
        $useSep = $method === PaymentProvider::CARD && $sep->enabled();
        $provider = $useSep ? null : $this->providers->forMethod($method);
        $providerId = $useSep ? SepGateway::ID : $provider->id();
        [$amount, $currency] = $method === PaymentProvider::CRYPTO
            ? [$plan->price_usd_cents ?? throw ApiException::invalid('NO_CRYPTO_PRICE', 'This plan cannot be paid in crypto'), 'USD']
            : [$this->lockedPrice($userId, $plan) ?? $plan->price_amount, $plan->price_currency];
        $order = PremiumOrder::create([
            'install_id' => $installId, 'user_id' => $userId, 'plan_id' => $plan->id, 'plan_name' => $plan->name, 'days' => $plan->days,
            'amount' => $amount, 'currency' => $currency, 'status' => 'PENDING', 'provider' => $providerId,
        ]);
        try { // the network call happens outside any database transaction
            $started = $useSep ? $sep->initiate($order) : $provider->initiate([
                'orderId' => $order->id, 'transactionId' => $order->id, 'amount' => $order->amount, 'currency' => $order->currency,
                'description' => 'ورق · '.$plan->name, 'callbackUrl' => PublicUrls::api('/premium/callback/'.strtolower($providerId)),
            ]);
        } catch (ProviderException $e) {
            $order->update(['status' => 'FAILED']);
            Log::warning("Payment provider {$providerId} could not start a premium payment: ".$e->getMessage());
            $code = $useSep && preg_match('/\ASEP_[A-Z0-9_-]+\z/', $e->getMessage()) ? $e->getMessage() : 'PAYMENT_PROVIDER_ERROR';
            throw new ApiException(502, $code, 'The payment gateway is unavailable, try again shortly');
        }
        $order->update(['provider_reference' => $started['reference']]);

        return ['orderId' => $order->id, 'paymentUrl' => $started['paymentUrl'], 'provider' => $providerId, 'method' => $method];
    }

    /**
     * The gateway sent the browser back: ask the gateway whether it was paid (never trust the parameters), and on
     * success start the membership. Repeated callbacks start it once.
     *
     * @return array{status: string, orderId: ?string} status: PAID, CANCELLED, FAILED, PENDING, UNKNOWN
     */
    public function handleCallback(string $providerId, array $params): array
    {
        $provider = $this->providers->forCallback($providerId);
        $reference = $provider->extractReference($params);
        $order = $reference === null ? null : PremiumOrder::where('provider', $provider->id())->where('provider_reference', $reference)->first();
        if ($order === null) {
            return ['status' => 'UNKNOWN', 'orderId' => null];
        }
        if ($order->status !== 'PENDING') {
            return ['status' => $order->status, 'orderId' => $order->id];
        }
        if ($provider->isCancelled($params)) {
            $order->update(['status' => 'CANCELLED']);

            return ['status' => 'CANCELLED', 'orderId' => $order->id];
        }
        $v = $provider->verify($reference, $order->amount, $order->currency);
        if ($v['outcome'] === 'PENDING') {
            return ['status' => 'PENDING', 'orderId' => $order->id];
        }
        $status = DB::transaction(function () use ($order, $v) {
            $o = PremiumOrder::whereKey($order->id)->lockForUpdate()->first();
            if ($o->status !== 'PENDING') {
                return $o->status;
            }
            if ($v['outcome'] !== 'SUCCEEDED') {
                $o->update(['status' => 'FAILED']);

                return 'FAILED';
            }
            $this->settle($o, $v['paymentId']);
            return 'PAID';
        });
        if ($status === 'PAID' && $order->user_id !== null) {
            app(\App\Services\Referral\ReferralService::class)->onPurchase($order->user_id); // an invited friend who buys
        }

        return ['status' => $status, 'orderId' => $order->id];
    }

    public function handleSepCallback(array $params): array
    {
        $params = SepReservation::fields($params);
        $match = SepReservation::lookup(PremiumOrder::query(), $params['ResNum']);
        if (!$match) {
            return ['status' => 'UNKNOWN', 'orderId' => null];
        }
        [$order, $terminal] = $match;
        if ($order->status !== 'PENDING' || ($params['State'] ?? null) !== 'OK'
            || ! in_array($params['Status'] ?? null, [2, '2'], true)) {
            return ['status' => $order->status, 'orderId' => $order->id];
        }
        $reference = $params['RefNum'] ?? null;
        if (! is_string($reference) || ! preg_match('~\A[A-Za-z0-9+/=_-]{1,100}\z~D', $reference)) {
            return ['status' => 'PENDING', 'orderId' => $order->id];
        }
        $paidNow = false;
        $status = DB::transaction(function () use ($order, $reference, $terminal, &$paidNow) {
            $locked = PremiumOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->provider !== SepGateway::ID || $locked->provider_reference !== $order->provider_reference) {
                return 'UNKNOWN';
            }
            if ($locked->status !== 'PENDING') {
                return $locked->status;
            }
            $hash = hash('sha256', $reference);
            if (DB::table('sep_payment_receipts')->where('reference_hash', $hash)->exists()
                || ! app(SepGateway::class)->verify($reference, $terminal, $locked->amount)
                || ! DB::table('sep_payment_receipts')->insertOrIgnore(['reference_hash' => $hash, 'order_id' => $locked->id])) {
                return 'PENDING';
            }
            $this->settle($locked, $reference);
            $paidNow = true;
            return 'PAID';
        });
        if ($paidNow && $order->user_id !== null) {
            app(\App\Services\Referral\ReferralService::class)->onPurchase($order->user_id);
        }

        return ['status' => $status, 'orderId' => $order->id];
    }

    private function settle(PremiumOrder $order, ?string $paymentId): void
    {
        $order->update(['status' => 'PAID', 'paid_at' => Carbon::now(), 'payment_id' => $paymentId]);
        $subscription = $this->add($order->install_id, $order->user_id, $order->days, 'PURCHASE', ['order_id' => $order->id]);
        app(\App\Services\Accounting\AccountingService::class)->recordPremiumSale($order->fresh());
        $this->audit->system('PREMIUM_PURCHASED', 'PremiumOrder', $order->id,
            "plan={$order->plan_id} amount={$order->amount} subscription={$subscription->id}");
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The price this member keeps (config varagh.premium.price_lock): a member who renews a plan of the same length
     * before their paid membership runs out (or within price_lock_grace_days after) pays what they paid last time,
     * when that is less than today's price. Null: today's price.
     */
    private function lockedPrice(string $userId, PremiumPlan $plan): ?int
    {
        if (! (bool) config('varagh.premium.price_lock', false)) {
            return null;
        }
        $last = PremiumOrder::where('user_id', $userId)->where('status', 'PAID')->where('currency', $plan->price_currency)
            ->where('days', $plan->days)->orderByDesc('paid_at')->first();
        if ($last === null || (int) $last->amount >= (int) $plan->price_amount) {
            return null;
        }
        // the paid membership still running, or ended within the grace days
        $grace = max(0, (int) config('varagh.premium.price_lock_grace_days', 0));
        $ends = PremiumSubscription::where('user_id', $userId)->where('source', 'PURCHASE')->whereNull('revoked_at')->max('ends_at');
        $running = PremiumSubscription::where('user_id', $userId)->where('source', 'PURCHASE')->whereNull('revoked_at')->whereNull('ends_at')->exists();
        if (! $running && ($ends === null || Carbon::parse($ends, 'UTC')->addDays($grace)->isPast())) {
            return null;
        }

        return (int) $last->amount;
    }

    private function forget(): void
    {
        if (app()->bound('request')) {
            foreach (array_keys(request()->attributes->all()) as $k) {
                if (str_starts_with((string) $k, 'premium:')) {
                    request()->attributes->remove($k);
                }
            }
        }
    }

    /**
     * Gold given to this phone before anyone signed in on it (the welcome gift to the first installs, a grant from the
     * panel, an older purchase) goes to the first account that signs in here, once: later accounts on the same phone
     * do not get it again.
     */
    private function claim(string $installId, string $userId): void
    {
        if (! PremiumSubscription::where('install_id', $installId)->whereNull('user_id')->whereNull('revoked_at')->exists()) {
            return;
        }
        DB::transaction(function () use ($installId, $userId) {
            \App\Models\User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $pending = PremiumSubscription::where('install_id', $installId)->whereNull('user_id')
                ->whereNotNull('gift_id')->whereNull('revoked_at')->lockForUpdate()->get();
            foreach ($pending as $gift) {
                if (PremiumSubscription::where('user_id', $userId)->where('gift_id', $gift->gift_id)->exists()) {
                    $gift->update(['revoked_at' => Carbon::now()]);
                }
            }
            $claimed = PremiumSubscription::where('install_id', $installId)->whereNull('user_id')->whereNull('revoked_at')->update(['user_id' => $userId]);
            if ($claimed > 0) {
                PremiumOrder::where('install_id', $installId)->whereNull('user_id')->update(['user_id' => $userId]);
                $this->audit->user($userId, 'PREMIUM_CLAIMED', 'User', $userId, "install={$installId} stretches={$claimed}");
            }
        });
    }

    /** The account that claimed this phone's gold, if any. */
    private function ownerOf(string $installId): ?string
    {
        return PremiumSubscription::where('install_id', $installId)->whereNotNull('user_id')->orderByDesc('created_at')->value('user_id');
    }

    /** For the panel: the membership attached to a phone, whether or not someone has signed in on it yet. */
    public function statusOfInstall(string $installId): array
    {
        $owner = $this->ownerOf($installId);
        if ($owner !== null) {
            return $this->status(null, $owner);
        }
        $active = PremiumSubscription::where('install_id', $installId)->whereNull('revoked_at')->get()->first(fn ($s) => $s->isActive());

        return $active === null
            ? ['active' => false, 'since' => null, 'endsAt' => null, 'lifetime' => false, 'source' => null]
            : ['active' => true, 'since' => $active->starts_at, 'endsAt' => $active->ends_at, 'lifetime' => $active->ends_at === null, 'source' => $active->source];
    }

    /** Rows of this reader: their account's, or (no account) their installation's. */
    private function ofReader(Builder $q, ?string $installId, ?string $userId): Builder
    {
        if ($userId !== null) {
            return $q->where('user_id', $userId); // another account on this phone never sees this one's gold
        }
        return $q->where(function ($w) use ($installId, $userId) {
            if ($userId !== null) {
                $w->orWhere('user_id', $userId);
            }
            if ($installId !== null) {
                $w->orWhere('install_id', $installId);
            }
        });
    }
}
