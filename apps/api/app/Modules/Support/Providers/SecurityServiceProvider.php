<?php

declare(strict_types=1);

namespace App\Modules\Support\Providers;

use App\Modules\Support\InternalClients;
use App\Modules\Support\TrustedProxies;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * The edge: which callers are trusted to speak for someone else, and how
 * often anyone may ask (config/security.php).
 *
 * Named rate limiters for the API.
 *
 * One limiter, two ceilings. Which one a request gets depends on whether it
 * came from the application's own web tier or from somewhere else:
 *
 *  - the web tier is the only caller in normal operation, and every request it
 *    makes stands for many visitors, so it gets a ceiling high enough that real
 *    traffic never reaches it and low enough that a retry loop does;
 *  - anything else is not supposed to exist, and gets the public limit.
 *
 * Both are keyed by address, so a limit spent by one caller is not a limit
 * taken from another.
 *
 * What this deliberately does not attempt is a per-visitor limit. Laravel
 * cannot see visitors: they are behind the web tier, which fetches the API over
 * the private network on their behalf, so counting them here would mean
 * counting all of them as one and letting the first busy minute lock out the
 * country. That limit lives in apps/web/src/middleware.ts, at the last layer
 * that can still tell visitors apart.
 */
final class SecurityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->trustTheConfiguredProxies();

        RateLimiter::for('public-read', function (Request $request): Limit {
            $address = $request->ip();

            $perMinute = InternalClients::matches($address)
                ? (int) config('security.throttle.internal_read_per_minute')
                : (int) config('security.throttle.public_read_per_minute');

            /*
             * by() needs a stable key. A request with no resolvable address
             * must not share a bucket with every other such request — that
             * would let one of them spend the limit for all — so it falls back
             * to a per-request key, which is effectively no limit. Not a hole:
             * a request with no address cannot reach this application over the
             * network in any deployed configuration.
             */
            return Limit::perMinute($perMinute)->by($address ?? 'unknown:'.$request->fingerprint());
        });

        /*
         * Corrections (HW-E15-F01-T01, FR-COR-02). The outer gate on the only
         * write this platform takes without an account: the real limits are
         * in CorrectionRateLimits, which counts a correction that was
         * actually accepted, and this one stops a flood before it reaches a
         * database at all.
         *
         * Keyed by ADDRESS and not by account, which is the opposite of the
         * uploads limiter and is the whole reason this is a separate one:
         * `by($request->user()?->getAuthIdentifier())` is the empty string
         * for everybody who is not signed in, so one bucket would be shared
         * by every signed-out reader in the country and the first person to
         * send twenty corrections would close the form for all of them.
         */
        RateLimiter::for('corrections', fn (Request $request): Limit => Limit::perHour(
            (int) config('security.throttle.corrections_per_hour', 20),
        )->by($request->ip() ?? 'unknown:'.$request->fingerprint()));

        // Flagging and confirming a report (FR-ISS-13, FR-ISS-14). By address
        // for the reason above: neither needs an account.
        RateLimiter::for('reader-actions', fn (Request $request): Limit => Limit::perHour(
            (int) config('security.throttle.reader_actions_per_hour', 120),
        )->by($request->ip() ?? 'unknown:'.$request->fingerprint()));
    }

    /**
     * Who may set X-Forwarded-* — read from the configuration, here, rather
     * than in bootstrap/app.php.
     *
     * bootstrap/app.php used to pass this to trustProxies() as
     * env('TRUSTED_PROXIES', <private ranges>). That closure runs from
     * afterResolving(HttpKernel::class), which happens BEFORE Laravel
     * bootstraps and loads the .env file, so env() always returned null and
     * the hardcoded default always won. The setting documented in
     * config/security.php and shipped in .env.example did nothing at all: a
     * stack that narrowed it still trusted every private range, and one that
     * needed a proxy outside those ranges could not name it.
     *
     * A provider's boot() runs after the configuration is loaded and before
     * any middleware handles a request, and TrustProxies::at() is the
     * framework's own setter for exactly this, so the value the operator set
     * is the value in force. The header mask stays in bootstrap/app.php: it
     * is a constant, and a constant is safe to set while the kernel is being
     * built.
     */
    private function trustTheConfiguredProxies(): void
    {
        TrustProxies::at(TrustedProxies::from(config()->string('security.trusted_proxies')));
    }
}
