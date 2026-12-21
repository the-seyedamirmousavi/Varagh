<?php

namespace App\Services\Admin;

use App\Support\Sql;
use App\Models\User;
use App\Services\AuditService;
use App\Services\PhoneNumbers;
use App\Support\ApiException;
use App\Support\Util;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Looking up readers, switching accounts off and handing out (or taking back) the administrator role. */
class AdminUserService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function list(?string $q, int $page, int $size): array
    {
        $page = Util::clampPage($page);
        $size = Util::clampSize($size, 100);
        $query = User::query();
        if ($q !== null && trim($q) !== '') {
            $needle = mb_strtolower(trim($q));
            $like = '%'.Util::escapeLike($needle).'%';
            $phone = PhoneNumbers::normalize($q);
            $query->where(function ($w) use ($like, $phone) {
                $w->whereRaw("lower(coalesce(email, '')) like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(username) like ? ".Sql::likeEscape(), [$like])
                    ->orWhereRaw("lower(display_name) like ? ".Sql::likeEscape(), [$like]);
                if ($phone !== null) {
                    $w->orWhere('phone', $phone);
                }
            });
        }
        $query->orderByDesc('created_at');
        $total = (clone $query)->count();
        $users = $query->forPage($page + 1, $size)->get();
        $gold = self::goldUserIds($users->pluck('id')->all());
        $rows = $users->map(fn (User $u) => $this->view($u) + ['gold' => isset($gold[$u->id])])->all();

        return Util::page($rows, $page, $size, $total);
    }

    /** Which of [$ids] are gold members right now (memberships of their own account). @return array<string, true> */
    public static function goldUserIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $now = Carbon::now()->format('Y-m-d H:i:s.u');

        return DB::table('premium_subscriptions')->whereIn('user_id', $ids)->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->pluck('user_id')->mapWithKeys(fn ($id) => [$id => true])->all();
    }

    public function view(User $u): array
    {
        return [
            'id' => $u->id,
            'username' => $u->username,
            'displayName' => $u->display_name,
            'email' => $u->email,
            'phone' => $u->phone === null ? null : PhoneNumbers::masked($u->phone),
            'roles' => $u->roleList(),
            'enabled' => (bool) $u->enabled,
            'createdAt' => Util::ms($u->created_at),
            'purchases' => DB::table('entitlements')->where('user_id', $u->id)->where('status', 'ACTIVE')->count(),
        ];
    }

    public function setEnabled(string $adminId, string $userId, bool $enabled, ?string $reason = null): array
    {
        $user = $this->find($userId);
        if ($user->id === $adminId) {
            throw ApiException::conflict('CANNOT_CHANGE_SELF', 'You cannot switch off your own account');
        }
        $user->enabled = $enabled;
        $user->ban_reason = $enabled ? null : $reason;
        $user->updated_at = Carbon::now();
        $user->save();
        $this->audit->admin($adminId, $enabled ? 'USER_ENABLED' : 'USER_DISABLED', 'User', $userId);

        return $this->view($user);
    }

    public function setAdmin(string $adminId, string $userId, bool $admin): array
    {
        $user = $this->find($userId);
        if ($user->id === $adminId) {
            throw ApiException::conflict('CANNOT_CHANGE_SELF', 'You cannot change your own role');
        }
        $user->roles = $admin ? 'USER,ADMIN' : 'USER';
        $user->updated_at = Carbon::now();
        $user->save();
        $this->audit->admin($adminId, $admin ? 'ADMIN_GRANTED' : 'ADMIN_REVOKED', 'User', $userId);

        return $this->view($user);
    }

    private function find(string $id): User
    {
        return (Str::isUuid($id) ? User::find($id) : null) ?? throw ApiException::notFound('USER_NOT_FOUND', 'User not found');
    }
}
