<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Commerce\PremiumGiftService;
use App\Services\Commerce\PremiumService;
use App\Models\User;
use App\Services\Identity\UserLookup;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «اشتراک طلایی»: who is a member, making someone one, and the plans readers buy (bank card or crypto). */
class PremiumPanelController extends Controller
{
    public function __construct(private readonly PremiumService $premium, private readonly PremiumGiftService $gifts)
    {
    }

    public function index(Request $request): View
    {
        $all = $request->boolean('all');
        $q = trim((string) $request->query('q', ''));
        $found = $q === '' ? null : UserLookup::find($q);

        return view('panel.premium', [
            'gifts' => $this->gifts->campaigns(),
            'members' => $q !== '' && $found === null ? [] : $this->premium->subscriptions(200, $all || $found !== null, $found?->id),
            'showAll' => $all,
            'q' => $q,
            'activeCount' => $this->premium->activeCount(),
            'plans' => $this->premium->plans(includeInactive: true),
            'purchaseSwitch' => (bool) config('varagh.premium.purchase_enabled'),
            'methods' => $this->premium->paymentMethods(),
        ]);
    }

    /**
     * Makes someone gold: by mobile number, e-mail or username («who»), from a user's page (userId), or for a phone
     * nobody has signed in on yet (installId, from the phone's page in the statistics).
     */
    public function grant(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'who' => ['nullable', 'string', 'max:254'], 'userId' => ['nullable', 'uuid'], 'installId' => ['nullable', 'string', 'max:64'],
            'days' => ['nullable', 'integer', 'min:1', 'max:36500'], 'note' => ['nullable', 'string', 'max:200'],
        ]);
        $admin = CurrentUser::requireId();
        $user = null;
        if (! empty($data['userId'])) {
            $user = User::find(strtolower($data['userId']));
        } elseif (trim((string) ($data['who'] ?? '')) !== '') {
            $user = UserLookup::find($data['who']);
            if ($user === null) {
                return back()->withInput()->with('error', 'کسی با این شماره، ایمیل یا نام کاربری پیدا نشد. اگر هنوز در اپ وارد نشده، '
                    .'اول یک بار با همین شماره وارد اپ شود؛ بعد اینجا طلایی‌اش کنید.');
            }
        } elseif (! empty($data['installId'])) {
            $this->premium->grant($admin, trim($data['installId']), null, self::days($data), $data['note'] ?? null);

            return back()->with('ok', 'این گوشی طلایی شد؛ کسی که روی آن وارد اپ شود، طلایی است.');
        }
        if ($user === null) {
            return back()->withInput()->with('error', 'شمارهٔ همراه، ایمیل یا نام کاربری را بنویسید.');
        }
        $this->premium->grant($admin, null, $user->id, self::days($data), $data['note'] ?? null);
        $days = self::days($data);

        return back()->with('ok', '«'.($user->display_name ?: $user->username).'» طلایی شد'
            .($days === null ? ' (همیشگی)' : ' برای '.\App\Support\Fa::num($days).' روز').'. دفعهٔ بعد که اپ را باز کند می‌بیند.');
    }

    public function revoke(string $id): RedirectResponse
    {
        $this->premium->revoke(CurrentUser::requireId(), $id);

        return back()->with('ok', 'این اشتراک لغو شد.');
    }

    public function createGift(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'days' => ['required', 'integer', 'min:1', 'max:36500'],
            'installs' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $this->gifts->create(CurrentUser::requireId(), $data['name'], (int) $data['days'], (int) $data['installs']);

        return back()->with('ok', 'هدیه شروع شد: از همین حالا نصب‌های تازه شمرده می‌شوند.');
    }

    public function toggleGift(Request $request, string $id): RedirectResponse
    {
        $this->gifts->setActive(CurrentUser::requireId(), $id, $request->boolean('active'));

        return back()->with('ok', $request->boolean('active') ? 'هدیه روشن شد.' : 'هدیه خاموش شد؛ نصب‌های تازه دیگر هدیه نمی‌گیرند.');
    }

    public function createPlan(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'price' => ['required', 'integer', 'min:1'], 'priceUsd' => ['nullable', 'numeric', 'min:0.01', 'max:100000'],
        ]);
        $usd = isset($data['priceUsd']) && $data['priceUsd'] !== '' ? (int) round(((float) $data['priceUsd']) * 100) : null;
        $this->premium->createPlan(CurrentUser::requireId(), $data['name'], self::days($data), (int) $data['price'], $usd);

        return back()->with('ok', 'پلن ساخته شد.');
    }

    /** Days from the form; a blank field means for ever. */
    private static function days(array $data): ?int
    {
        return isset($data['days']) && $data['days'] !== '' ? (int) $data['days'] : null;
    }

    public function togglePlan(Request $request, string $id): RedirectResponse
    {
        $this->premium->setPlanActive(CurrentUser::requireId(), $id, $request->boolean('active'));

        return back()->with('ok', 'پلن به‌روز شد.');
    }
}
