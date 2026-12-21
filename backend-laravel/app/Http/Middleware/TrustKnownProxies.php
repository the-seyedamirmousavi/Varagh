<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * X-Forwarded-For / -Proto are believed only when they come from a proxy we know: the host's own (private and
 * loopback addresses) or a CDN listed in VARAGH_TRUSTED_PROXIES ("*" trusts everyone, as before). Otherwise any client
 * could name itself a new address on every request and walk around every limit.
 */
class TrustKnownProxies extends TrustProxies
{
    protected function proxies()
    {
        $list = (array) config('varagh.security.trusted_proxies');

        return in_array('*', $list, true) ? '*' : $list;
    }
}
