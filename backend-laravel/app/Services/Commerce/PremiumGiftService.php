<?php

namespace App\Services\Commerce;

use App\Models\PremiumGift;
use App\Models\PremiumSubscription;
use App\Services\AuditService;
use App\Support\ApiException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gold membership as a welcome gift: "the first 100 installs get 6 months". A gift campaign counts installations
 * first seen at or after its start; each of the first [max_installs] gets [days] of gold once, the moment the app
 * first talks to the server. Installations from before the start are not counted (nor a reinstall's old id).
 *
 * The default campaign (config varagh.premium.welcome_gift) starts by itself with the first new installation after
 * the server is set up with it, so it counts from the day the app goes out. The panel shows and manages campaigns.
 */
class PremiumGiftService
{
    public function __construct(private readonly PremiumService $premium, private readonly AuditService $audit)
    {
    }

    /** Called once per installation, when it first shows up. Never throws: a gift must not break the app's request. */
    public function onNewInstall(string $installId, Carbon $firstSeen): void
    {
        try {
            $this->ensureDefault($firstSeen);
            $this->claim($installId, $firstSeen);
        } catch (Throwable $e) {
            Log::warning('Welcome gift not given: '.$e->getMessage(), ['install' => $installId]);
        }
    }

    /** The configured welcome gift, the first time there is any reason to have it (and never again once it exists). */
    public function ensureDefault(?Carbon $startsAt = null): void
    {
        $config = (array) config('varagh.premium.welcome_gift');
        if (! ($config['enabled'] ?? false) || PremiumGift::query()->exists()) {
            return;
        }
        PremiumGift::create([
            'name' => (string) ($config['name'] ?? 'هدیهٔ نصب'), 'days' => (int) $config['days'], 'max_installs' => (int) $config['installs'],
            'granted' => 0, 'starts_at' => $startsAt ?? Carbon::now(), 'active' => true,
        ]);
    }

    /** Gives [$installId] the running campaign's gift if it is among the first ones; the subscription, or null. */
    public function claim(string $installId, Carbon $firstSeen): ?PremiumSubscription
    {
        return DB::transaction(function () use ($installId, $firstSeen) {
            $at = $firstSeen->format('Y-m-d H:i:s.u');
            $gift = PremiumGift::where('active', true)->where('starts_at', '<=', $at)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
                ->whereColumn('granted', '<', 'max_installs')
                ->orderBy('starts_at')->lockForUpdate()->first();
            if ($gift === null || PremiumSubscription::where('gift_id', $gift->id)->where('install_id', $installId)->exists()) {
                return null;
            }
            $sub = $this->premium->giveGift($installId, $gift->days, $gift->id, $gift->name);
            $gift->increment('granted');
            $this->audit->system('PREMIUM_GIFT_GIVEN', 'PremiumGift', $gift->id, "install={$installId} number={$gift->granted}");

            return $sub;
        });
    }

    /** Campaigns, newest first, with how far each has got. */
    public function campaigns(): array
    {
        $this->ensureDefault();

        return PremiumGift::orderByDesc('starts_at')->get()->map(fn (PremiumGift $g) => [
            'id' => $g->id, 'name' => $g->name, 'days' => $g->days, 'maxInstalls' => $g->max_installs, 'granted' => $g->granted,
            'startsAt' => $g->starts_at, 'endsAt' => $g->ends_at, 'active' => $g->active,
            'full' => $g->granted >= $g->max_installs,
        ])->all();
    }

    public function create(string $adminId, string $name, int $days, int $installs): PremiumGift
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ApiException::invalid('INVALID_NAME', 'A name of up to 80 characters');
        }
        if ($days < 1 || $days > 36500 || $installs < 1 || $installs > 1_000_000) {
            throw ApiException::invalid('INVALID_GIFT', 'days 1–36500, installs 1–1000000');
        }
        $gift = PremiumGift::create(['name' => $name, 'days' => $days, 'max_installs' => $installs, 'granted' => 0, 'starts_at' => Carbon::now(), 'active' => true]);
        $this->audit->admin($adminId, 'PREMIUM_GIFT_CREATED', 'PremiumGift', $gift->id, "{$name}: {$installs} installs x {$days} days");

        return $gift;
    }

    public function setActive(string $adminId, string $id, bool $active): void
    {
        $gift = PremiumGift::find($id) ?? throw ApiException::notFound('GIFT_NOT_FOUND', 'Not found');
        $gift->update(['active' => $active]);
        $this->audit->admin($adminId, $active ? 'PREMIUM_GIFT_ENABLED' : 'PREMIUM_GIFT_DISABLED', 'PremiumGift', $gift->id);
    }
}
