<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A JSON body that does not parse is a 400 (like the rest of the contract), not an empty request. */
class RejectMalformedJson
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson() && $request->getContent() !== '') {
            json_decode($request->getContent());
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ApiException::badRequest('BAD_REQUEST', 'Malformed request');
            }
        }

        return $next($request);
    }
}
