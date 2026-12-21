<?php

namespace App\Http\Controllers;

use App\Services\Identity\AuthService;
use App\Services\Identity\OidcAuthService;
use App\Services\Identity\PhoneAuthService;
use App\Services\PhoneNumbers;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly PhoneAuthService $phone,
        private readonly OidcAuthService $oidc,
    ) {
    }

    /** Create an account and sign in. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'regex:/^[a-z0-9_.]{3,20}$/'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ]);

        return response()->json($this->auth->register($data['username'], $data['email'], $data['password'], $request->userAgent()));
    }

    /** Sign in with e-mail and password. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:254'], 'password' => ['required', 'string', 'max:128']]);

        return response()->json($this->auth->login($data['email'], $data['password'], $request->userAgent()));
    }

    /** The stand-in sign-in of a development server: {account: reader|gold|creator|creator2} (DemoDataService). */
    public function demo(Request $request): JsonResponse
    {
        $data = $request->validate(['account' => ['required', 'string', 'max:20']]);

        return response()->json(app(\App\Services\Demo\DemoDataService::class)->signIn($data['account'], $request->userAgent()));
    }

    /** Send a sign-in code by SMS to a mobile number (204 whether or not the number has an account). */
    public function phoneRequest(Request $request): Response
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $this->phone->requestCode($data['phone'], $request->ip());

        return response()->noContent();
    }

    /** Sign in (and create the account on first use) with the SMS code. */
    public function phoneVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'code' => ['required', 'string', 'regex:/^[0-9\x{06F0}-\x{06F9}\x{0660}-\x{0669}]{4,8}$/u'],
        ]);

        return response()->json($this->phone->verify($data['phone'], PhoneNumbers::asciiDigits($data['code']), $request->userAgent()));
    }

    /** Sign in with an OpenID Connect ID token (Google, Microsoft, Apple, ...). */
    public function oidc(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:40'],
            'idToken' => ['required', 'string', 'max:8192'],
            'nonce' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($this->oidc->signIn($data['provider'], $data['idToken'], $data['nonce'] ?? null, $request->userAgent()));
    }

    /** Exchange a refresh token for a new token pair (refresh tokens rotate). */
    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refreshToken' => ['required', 'string', 'max:200']]);

        return response()->json($this->auth->refresh($data['refreshToken'], $request->userAgent()));
    }

    /** Sign out: revokes the session of the given refresh token. */
    public function logout(Request $request): Response
    {
        $data = $request->validate(['refreshToken' => ['required', 'string', 'max:200']]);
        $this->auth->logout($data['refreshToken']);

        return response()->noContent();
    }

    /** Sign out of every device. */
    public function logoutAll(): Response
    {
        $this->auth->logoutEverywhere(CurrentUser::requireId());

        return response()->noContent();
    }
}
