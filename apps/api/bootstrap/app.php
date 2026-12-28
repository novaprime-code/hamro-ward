<?php

declare(strict_types=1);

use App\Modules\Audit\Http\Middleware\AssignRequestId;
use App\Modules\Staff\Http\Middleware\AuthenticateForHost;
use App\Modules\Staff\Http\Middleware\ConfigureAuthForHost;
use App\Modules\Staff\Http\Middleware\EnsureAdminHost;
use App\Modules\Support\Http\Problem;
use App\Modules\Support\Validation\FailedRules;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api_v1.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Tenancy resolution middleware is registered here in HW-E29-F03-T01.
        /*
         * Sign-in is Fortify, sessions are Sanctum's cookie-based SPA mode
         * (docs/12 §11, D-033). The host picks the guard, the password
         * broker and the session cookie before any session starts —
         * appended, so it runs after TrustProxies and sees the forwarded host.
         */
        /*
         * First, so that every audit event any later middleware or any
         * controller writes carries the id, and so the header comes back on
         * a refusal as well as on a success (docs/06 §19.2).
         */
        $middleware->prepend(AssignRequestId::class);

        $middleware->append(ConfigureAuthForHost::class);

        // Session and CSRF for /api requests from the two first-party hosts
        // (SANCTUM_STATEFUL_DOMAINS). The web tier's server-side reads carry
        // no Origin, so they stay stateless — and cacheable.
        $middleware->statefulApi();

        $middleware->alias(['auth.host' => AuthenticateForHost::class]);

        // Off the admin host, /api/v1/staff/* is a 404 before session, CSRF
        // or authentication can answer 419 or 401 and admit that it exists.
        $middleware->append(EnsureAdminHost::class);

        /*
         * Which headers a trusted caller may set. WHICH callers are trusted
         * is not decided here: see SecurityServiceProvider, which reads
         * security.trusted_proxies once the configuration exists.
         *
         * It cannot be decided here, and that was a real bug. This closure
         * runs from afterResolving(HttpKernel::class) — before Laravel
         * bootstraps and loads the .env file — so the env('TRUSTED_PROXIES')
         * that used to stand here always returned null and the hardcoded
         * default always won, whatever the operator had configured.
         *
         * The header mask is a constant, so setting it at this point is
         * safe. X-Forwarded-For decides what $request->ip() returns, which
         * rate limiting, the audit log and a citizen's report all record;
         * X-Forwarded-Host decides whether a request is on the admin host,
         * and therefore which guard can sign in.
         */
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * Signed out, on the API, as RFC 9457 problem+json (docs/06 §16).
         *
         * Laravel's own answer is {"message": "Unauthenticated."}, which a
         * client cannot tell apart from any other refusal — and the report
         * flow has to (HW-E11-F01-T02): "sign in", "verify your address" and
         * "you have reached today's limit" are three different screens, and
         * only `type` distinguishes them. The refusals the submission
         * endpoints raise render themselves (Issues\Exceptions\
         * SubmissionRefused); this is the one that is thrown by middleware,
         * before any of this application's code runs.
         *
         * Scoped to api/v1 on purpose. Fortify's own routes are form posts
         * from a browser session, and their bodies are a different contract.
         * Sweeping the REST of the API's errors — 404, 422, 429 — into
         * problem+json is its own task, not a side effect of this one.
         */
        $exceptions->render(function (AuthenticationException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return Problem::response(
                type: 'not-signed-in',
                title: 'Not signed in',
                status: 401,
                detail: 'Sign in to continue.',
            );
        });

        /*
         * A 422 keeps Laravel's shape and gains `rules`, the same facts in a
         * form a browser can translate (HW-E15-F03-T02).
         *
         * Not problem+json: `errors` is the contract every form in the web
         * tier already reads, and forty-seven tests assert it. Sweeping the
         * API's remaining errors into problem+json is still its own task; this
         * adds a member and takes nothing away, so a client that has never
         * heard of `rules` keeps working and keeps showing the English.
         */
        $exceptions->render(function (ValidationException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/v1/*') || $request->expectsJson() === false) {
                return null;
            }

            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
                'rules' => FailedRules::from($exception->validator),
            ], $exception->status);
        });
    })->create();
