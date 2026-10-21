<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\Developer\DeveloperTokenService;
use App\Support\CurrentUser;
use App\Support\PublicUrls;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The developer's corner: tokens for the MCP server and how to connect Claude Code to it. */
class DeveloperPanelController extends Controller
{
    public function __construct(private readonly DeveloperTokenService $tokens)
    {
    }

    public function index(): View
    {
        return view('panel.developer', [
            'tokens' => $this->tokens->list(),
            'mcpUrl' => PublicUrls::base().'/v1/mcp',
            'newToken' => session('new_token'),
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'days' => ['nullable', 'integer', 'min:1', 'max:3650']]);
        $made = $this->tokens->create(CurrentUser::requireId(), $data['name'], isset($data['days']) ? (int) $data['days'] : null);

        // shown once on the next page; it is not stored anywhere in clear text
        return redirect()->route('panel.developer')->with('new_token', $made['token'])->with('ok', 'توکن ساخته شد. همین حالا کپی‌اش کنید؛ دیگر نشان داده نمی‌شود.');
    }

    public function revoke(string $id): RedirectResponse
    {
        $this->tokens->revoke(CurrentUser::requireId(), $id);

        return back()->with('ok', 'توکن باطل شد؛ هر جا با آن وصل شده بودید، دیگر کار نمی‌کند.');
    }
}
