<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The creators' web dashboard: a session started from a one-time link the app opens (see BusinessService). */
class CreatorSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get('creator_id');
        $user = is_string($id) ? User::find($id) : null;
        if ($user === null || ! $user->enabled) {
            $request->session()->forget('creator_id');

            return redirect()->route('dashboard.login');
        }
        $request->attributes->set('creator', $user);
        $request->attributes->set('auth_user_id', $user->id);

        return $next($request);
    }
}
