<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Developer\DeveloperTokenService;
use App\Services\Developer\StudioTokenService;
use App\Support\CurrentUser;
use App\Support\PublicUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\DB;


/** The developer's corner: tokens for the MCP server and how to connect Claude Code to it. */
class DeveloperPanelController extends Controller
{
    public function __construct(
        private readonly DeveloperTokenService $tokens,
        private readonly StudioTokenService $studioTokens,
    ) {
    }

    public function updateStudioComputer(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['studio_ui' => ['required', 'in:full,normal']]);
        $this->tokens->setStudioUi(CurrentUser::requireId(), $id, $data['studio_ui']);

        return back()->with('ok', 'سطح نمایش کامپیوتر ذخیره شد.');
    }

    public function studioComputers(Request $request): View
    {
        $filter = $request->validate(['device' => ['nullable', 'uuid']]);
        $events = DB::table('audit_log as a')
            ->join('developer_tokens as t', 't.id', '=', 'a.studio_token_id')
            ->leftJoin('books as b', 'b.id', '=', 'a.entity_id')
            ->where('a.entity_type', 'Book')
            ->when($filter['device'] ?? null, fn ($query, $id) => $query->where('t.id', $id))
            ->orderByDesc('a.occurred_at')->orderByDesc('a.id')
            ->select('a.occurred_at', 'a.action', 'a.details', 'a.entity_id', 't.name as device', 'b.title')
            ->paginate(40)->withQueryString();

        return view('panel.studio-computers', [
            'devices' => $this->tokens->list(), 'events' => $events,
            'selectedDevice' => $filter['device'] ?? '',
        ]);
    }

    public function index(): View
    {
        return view('panel.developer', [
            'tokens' => $this->tokens->list(),
            'mcpUrl' => PublicUrls::base().'/v1/mcp',
            'apiUrl' => PublicUrls::base().'/v1',
            'newToken' => session('new_token'),
            'studioTokens' => $this->studioTokens->list(),
        ]);
    }

    public function revokeStudio(string $id): RedirectResponse
    {
        $this->studioTokens->revoke(CurrentUser::requireId(), $id);

        return back()->with('ok', 'توکن استودیو باطل شد؛ استودیویی که با آن وصل بود دیگر نمی‌تواند کتاب بفرستد.');
    }

    public function create(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'days' => ['nullable', 'integer', 'min:1', 'max:3650']]);
        $studioUi = $request->validate(['studio_ui' => ['nullable', 'in:full,normal']]);
        $made = $this->tokens->create(CurrentUser::requireId(), $data['name'], isset($data['days']) ? (int) $data['days'] : null, $studioUi['studio_ui'] ?? 'full');

        // shown once on the next page; it is not stored anywhere in clear text
        return redirect()->route('panel.developer')->with('new_token', $made['token'])->with('ok', 'توکن ساخته شد. همین حالا کپی‌اش کنید؛ دیگر نشان داده نمی‌شود.');
    }

    public function revoke(string $id): RedirectResponse
    {
        $this->tokens->revoke(CurrentUser::requireId(), $id);

        return back()->with('ok', 'توکن باطل شد؛ هر جا با آن وصل شده بودید، دیگر کار نمی‌کند.');
    }

    /** Can this server reach Google to check sign-ins (discovery document and signing keys)? */
    public function googleCheck(): RedirectResponse
    {
        $issuer = 'https://accounts.google.com';
        try {
            $discovery = \Illuminate\Support\Facades\Http::timeout(10)->acceptJson()->get($issuer.'/.well-known/openid-configuration')->throw()->json();
            $keys = \Illuminate\Support\Facades\Http::timeout(10)->acceptJson()->get((string) ($discovery['jwks_uri'] ?? ''))->throw()->json('keys');
            if (($discovery['issuer'] ?? null) !== $issuer || ! is_array($keys) || $keys === []) {
                throw new \RuntimeException('unexpected answer');
            }
        } catch (\Throwable $e) {
            return back()->with('error', 'این سرور به گوگل وصل نمی‌شود، پس ورود با گوگل کار نمی‌کند: '.mb_substr($e->getMessage(), 0, 160));
        }
        $enabled = (bool) config('varagh.auth.oidc_login_enabled');

        return back()->with($enabled ? 'ok' : 'error', $enabled
            ? 'اتصال به گوگل برقرار است ('.count($keys).' کلید امضا گرفته شد)؛ ورود با گوگل روی این سرور کار می‌کند.'
            : 'اتصال به گوگل برقرار است، ولی ورود با گوگل خاموش است (VARAGH_LOGIN_OIDC).');
    }
}
