<?php

namespace App\Http\Controllers;

use App\Services\Identity\OidcAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the app has to know before anybody is signed in: whether sign-in is required, which sign-in methods
 * exist and how to reach the OpenID Connect providers. Nothing here is secret (client ids of public mobile
 * clients are not secrets).
 */
class AppConfigController extends Controller
{
    /**
     * loginRequired false: readers can browse and download free books without an account. Paid books,
     * purchases, library sync and social features always need one.
     */
    /**
     * Where this reader is taken to be and what follows from it (not cached: it depends on the account, the phone and
     * the address): region IR = Persian and toman, INTL = English and US dollars.
     */
    public function region(Request $request): JsonResponse
    {
        return response()->json(\App\Support\Region::of($request))->header('Cache-Control', 'no-store');
    }

    public function config(): JsonResponse
    {
        $auth = config('varagh.auth');
        $providers = ! $auth['oidc_login_enabled'] ? [] : array_map(function (array $p) {
            $clientIds = array_values((array) ($p['client_ids'] ?? []));

            return [
                'id' => $p['id'],
                'name' => $p['name'] ?? $p['id'],
                'issuer' => $p['issuer'],
                'clientId' => ($p['app_client_id'] ?? '') !== '' ? $p['app_client_id'] : ($clientIds[0] ?? ''),
                'scopes' => ! empty($p['scopes']) ? array_values($p['scopes']) : ['openid', 'email', 'profile'],
            ];
        }, array_values((array) $auth['oidc_providers']));

        return response()->json([
            'loginRequired' => (bool) $auth['login_required'],
            'loginMethods' => [
                'password' => (bool) $auth['password_login_enabled'],
                'phone' => (bool) $auth['phone_login_enabled'],
                'oidc' => (bool) $auth['oidc_login_enabled'] && $providers !== [],
            ],
            'oidcProviders' => $providers,
            // development servers only: one-tap sign-in to the sample accounts
            'demoAccounts' => \App\Services\Demo\DemoDataService::accounts(),
            'analyticsEnabled' => (bool) config('varagh.analytics.enabled'),
            // when the app asks readers what they think (panel «نظرها و نظرسنجی»)
            'terms' => \App\Services\Settings\AppSettings::terms(),
            'survey' => app(\App\Services\Feedback\FeedbackService::class)->settings(),
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
