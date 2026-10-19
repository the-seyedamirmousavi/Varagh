<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use App\Support\CurrentUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Run after "jwt": only accounts with the ADMIN role pass. */
class RequireAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! CurrentUser::isAdmin()) {
            throw ApiException::forbidden('FORBIDDEN', 'Access denied');
        }

        return $next($request);
    }
}
