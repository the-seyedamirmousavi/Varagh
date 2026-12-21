<?php

use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\RejectMalformedJson;
use App\Http\Middleware\RequireAdmin;
use App\Support\ApiException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

require __DIR__.'/zero-config.php'; // secrets and database defaults, see that file

/** The error body of docs/api-contract.yaml: a human-readable message and a stable code. */
$error = static function (int $status, string $code, string $message, array $extra = [], array $headers = []) {
    return response()->json(array_merge(['message' => $message, 'code' => $code], $extra), $status, $headers);
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [\App\Http\Middleware\SiteHeaders::class]);
        $middleware->alias([
            'jwt' => AuthenticateJwt::class,
            'admin' => RequireAdmin::class,
            'panel' => \App\Http\Middleware\PanelAuth::class,
            'creator' => \App\Http\Middleware\CreatorSession::class,
            'chunked' => \App\Http\Middleware\AssembleChunkedUploads::class,
            'developer' => \App\Http\Middleware\DeveloperTokenAuth::class,
            'mcp.origin' => \App\Http\Middleware\McpOrigin::class,
        ]);
        // Passwords and book titles are taken exactly as sent: no trimming, no "" -> null conversion.
        $middleware->remove([
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        ]);
        // Every /v1 request is written to the API log (panel «لاگ درخواست‌ها»), even the ones turned away early.
        $middleware->prepend(\App\Http\Middleware\LogApiRequests::class);
        $middleware->api(prepend: [RejectMalformedJson::class]);
        $middleware->api(append: [\App\Http\Middleware\RememberInstall::class]);
        // Behind a hosting panel's proxy the request says http while the visitor used https: believe X-Forwarded-*, but
        // only from the proxies we know (config varagh.security.trusted_proxies), never from the client itself.
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustKnownProxies::class);
        // Floods are turned away right after the real client address is known, before sessions, the database or any
        // controller (those run in the route groups, after every global middleware).
        $middleware->append(\App\Http\Middleware\Shield::class);
        // No cron on the host? Due scheduled work (expiring orders, payment checks, purging) runs after ordinary requests.
        $middleware->append(\App\Http\Middleware\RunScheduleWithoutCron::class);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($error): void {
        // The API always answers JSON; the admin panel (HTML forms) gets redirects and flash messages instead.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ! $request->is('admin', 'admin/*', 'dashboard', 'dashboard/*'));

        // The host is not ready (database login, read-only folder...): say what to fix instead of an anonymous 500.
        $exceptions->render(function (\App\Support\SetupException $e, Request $request) use ($error) {
            if ($request->is('v1/*') || $request->expectsJson()) {
                return $error(503, 'SETUP_PROBLEM', $e->getMessage());
            }

            return response('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>راه‌اندازی ورق</title></head>'
                .'<body style="font:16px/1.9 Tahoma,sans-serif;max-width:620px;margin:12vh auto;padding:0 20px;color:#2b2b2b"><h1 style="font-size:22px">سرور هنوز آماده نیست</h1>'
                .'<p>'.e($e->getMessage()).'</p><p style="color:#8a8a8a;font-size:14px">پس از اصلاح، همین صفحه را دوباره باز کنید.</p></body></html>', 503, ['Content-Type' => 'text/html; charset=UTF-8']);
        });

        $exceptions->render(function (ApiException $e, Request $request) use ($error) {
            if ($request->is('admin', 'admin/*') && ! $request->expectsJson()) {
                return back()->withInput($request->except(['password', '_token']))->with('error', $e->getMessage());
            }
            if ($request->is('dashboard', 'dashboard/*') && ! $request->expectsJson()) { // the creators' dashboard speaks Persian
                return back()->withInput($request->except(['iban', '_token']))->with('error', \App\Http\Controllers\Dashboard\DashboardController::message($e));
            }

            return $error($e->status, $e->errorCode, $e->getMessage());
        });

        $exceptions->render(function (ValidationException $e, Request $request) use ($error) {
            if ($request->is('admin', 'admin/*', 'dashboard', 'dashboard/*') && ! $request->expectsJson()) {
                return null; // Laravel redirects back with the errors
            }
            $fields = [];
            foreach ($e->errors() as $field => $messages) {
                $fields[] = ['field' => $field, 'message' => $messages[0]];
            }
            $first = $fields === [] ? 'Validation failed' : $fields[0]['field'].': '.$fields[0]['message'];

            return $error(422, 'VALIDATION_FAILED', $first, ['fields' => $fields]);
        });

        $exceptions->render(fn (AuthenticationException $e) => $error(401, 'UNAUTHORIZED', 'Missing, invalid or expired credentials'));
        $exceptions->render(fn (ThrottleRequestsException $e) => $error(429, 'RATE_LIMITED', 'Too many requests, try again later',
            [], array_filter(['Retry-After' => $e->getHeaders()['Retry-After'] ?? '60'])));
        $exceptions->render(fn (PostTooLargeException $e) => $error(413, 'FILE_TOO_LARGE', 'The uploaded file is too large'));
        $exceptions->render(fn (ModelNotFoundException $e) => $error(404, 'NOT_FOUND', 'Not found'));
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($error) {
            // A person browsing the website gets its friendly page; the API and the panel keep their answers.
            if (! $request->is('v1/*', 'admin', 'admin/*', 'dashboard/*') && ! $request->expectsJson() && $request->isMethod('GET')) {
                return response()->view('site.missing', [], 404);
            }

            return $error(404, 'NOT_FOUND', 'Not found');
        });
        $exceptions->render(fn (MethodNotAllowedHttpException $e) => $error(405, 'METHOD_NOT_ALLOWED', 'Method not allowed'));
        $exceptions->render(fn (UnsupportedMediaTypeHttpException $e) => $error(415, 'UNSUPPORTED_MEDIA_TYPE', 'Unsupported content type'));
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($error) {
            $status = $e->getStatusCode();
            // The panel and the creators' dashboard are web pages: a form whose session ran out (419) goes back to
            // signing in, any other refusal shows Laravel's own page, never this API's JSON.
            if ($request->is('admin', 'admin/*') && ! $request->expectsJson()) {
                if ($status === 419) {
                    return redirect()->route('panel.login')->with('error', 'صفحه مدتی باز مانده بود و نشست شما تمام شده بود؛ لطفاً دوباره وارد شوید.');
                }

                return null;
            }
            if ($request->is('dashboard', 'dashboard/*') && ! $request->expectsJson()) {
                return $status === 419 ? redirect()->to('/dashboard')->with('error', 'نشست شما تمام شده بود؛ لطفاً دوباره امتحان کنید.') : null;
            }

            return $status >= 500
                ? $error(500, 'INTERNAL_ERROR', 'Something went wrong')
                : $error($status, $status === 403 ? 'FORBIDDEN' : 'BAD_REQUEST', $status === 403 ? 'Access denied' : 'Malformed request');
        });
        $exceptions->render(function (Throwable $e, Request $request) use ($error) {
            report($e);
            if ($request->is('admin', 'admin/*') && ! $request->expectsJson()) {
                return null; // the panel shows Laravel's own error page
            }

            return $error(500, 'INTERNAL_ERROR', 'Something went wrong');
        });
        $exceptions->dontReport([ApiException::class]);
    })->create();
