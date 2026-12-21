<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Security\ShieldService;
use App\Support\CurrentUser;
use App\Support\PhpSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\IpUtils;

/** «امنیت»: the shield against floods, the addresses it turned away, and the server's PHP. */
class SecurityPanelController extends Controller
{
    public function __construct(private readonly ShieldService $shield)
    {
    }

    public function index(Request $request): View
    {
        return view('panel.security', [
            'enabled' => $this->shield->enabled(),
            'limits' => config('varagh.security.shield'),
            'bans' => $this->shield->bans(),
            'myIp' => $request->ip(),
            // what the server sees: if every visitor looks like the host's own proxy, the CDN/proxy ranges are missing
            'remoteAddr' => (string) $request->server('REMOTE_ADDR'),
            'forwarded' => (string) $request->header('X-Forwarded-For', ''),
            'phpUpgrade' => PhpSecurity::upgradeTo(),
        ]);
    }

    public function ban(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ip' => ['required', 'ip'],
            'minutes' => ['required', 'integer', 'min:1', 'max:43200'],
        ], ['ip.ip' => 'نشانی IP درست نیست.']);
        if ($data['ip'] === $request->ip() || IpUtils::checkIp($data['ip'], ['127.0.0.1', '::1'])) {
            return back()->with('error', 'این نشانی خود شما یا خود سرور است؛ بسته نشد.');
        }
        $this->shield->ban($data['ip'], (int) $data['minutes'], 0, 'MANUAL', CurrentUser::requireId());

        return back()->with('ok', "نشانی {$data['ip']} بسته شد.");
    }

    public function unban(Request $request): RedirectResponse
    {
        $ip = (string) $request->validate(['ip' => ['required', 'ip']])['ip'];
        $this->shield->unban($ip);

        return back()->with('ok', "نشانی {$ip} باز شد.");
    }
}
