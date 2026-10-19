<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The admin panel's own sign-in: a session for an enabled account that has the ADMIN role. */
class PanelAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get('panel_admin_id');
        $user = is_string($id) ? User::find($id) : null;
        if ($user === null || ! $user->enabled || ! $user->isAdmin()) {
            $request->session()->forget('panel_admin_id');

            return redirect()->route('panel.login');
        }
        $request->attributes->set('panel_admin', $user);
        $request->attributes->set('auth_user_id', $user->id); // the services read the actor from here too

        return $next($request);
    }
}
