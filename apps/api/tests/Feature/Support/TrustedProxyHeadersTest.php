<?php

declare(strict_types=1);

use App\Modules\Support\Providers\SecurityServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;

/*
| Who is allowed to say where a request came from.
|
| tests/Unit/Support/TrustedProxiesTest.php pins the parsing of the setting.
| This pins the half that was broken: that the parsed value actually reaches
| the middleware, and that a request's host follows from it.
|
| The bug these tests exist for: bootstrap/app.php passed
| env('TRUSTED_PROXIES', <private ranges>) to trustProxies(). That closure runs
| from afterResolving(HttpKernel::class), before Laravel loads the .env file,
| so env() always returned null and the hardcoded private ranges always won.
| TRUSTED_PROXIES did nothing, in any deployment, and nothing said so — the
| application kept working, and the only symptom was that a stack whose proxy
| sits outside 10/8, 172.16/12 or 192.168/16 could not be believed, while one
| that had deliberately narrowed the list still believed all three.
|
| The value is now applied in SecurityServiceProvider::boot(), which runs after
| the configuration is loaded. Each test below re-runs that boot with a setting
| of its own, which is the same path a deployed stack takes.
*/

const FORWARDING_ADMIN_HOST = 'admin.hamroward.test';

/** What was in force before a test changed it. The framework keeps the proxy
 *  list in a static, so a test that left its own there would decide what every
 *  later test believes. */
final class ProxiesBefore
{
    public static mixed $middleware = null;

    public static mixed $config = null;
}

/** The value in force, as the framework stores it. */
function proxiesInForce(): mixed
{
    return (new ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies'))->getValue();
}

/** Apply a TRUSTED_PROXIES setting the way a booting application would. */
function applyTrustedProxies(string $configured): void
{
    config(['security.trusted_proxies' => $configured]);

    (new SecurityServiceProvider(app()))->boot();
}

/**
 * One request as the web tier makes it: from the loopback address the test
 * client uses, naming the admin host in X-Forwarded-Host.
 *
 * The staff API answers 404 off the admin host and 401 on it when nobody is
 * signed in, so those two codes say whether the forwarded host was believed.
 */
function forwardedToAdminHost(): int
{
    return testCase()
        ->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->getJson('/api/v1/staff/me', ['X-Forwarded-Host' => FORWARDING_ADMIN_HOST])
        ->getStatusCode();
}

beforeEach(function (): void {
    ProxiesBefore::$middleware = proxiesInForce();
    ProxiesBefore::$config = config('security.trusted_proxies');

    config(['staff.admin_host' => FORWARDING_ADMIN_HOST]);
});

afterEach(function (): void {
    $restore = ProxiesBefore::$middleware;

    TrustProxies::at(is_string($restore) || is_array($restore) ? $restore : []);
    config(['security.trusted_proxies' => ProxiesBefore::$config]);
});

it('puts the configured proxy list in force', function (): void {
    applyTrustedProxies('10.9.9.9, 10.9.9.10');

    expect(proxiesInForce())->toBe(['10.9.9.9', '10.9.9.10']);
});

it('believes a forwarded host from a caller the configuration names', function (): void {
    // The regression. 127.0.0.1 is in none of the three private ranges that
    // used to be hardcoded, so before the fix this request was a 404 however
    // the setting was written.
    applyTrustedProxies('127.0.0.1');

    expect(forwardedToAdminHost())->toBe(401);
});

it('believes a forwarded host from a caller inside a configured range', function (): void {
    applyTrustedProxies('127.0.0.0/8');

    expect(forwardedToAdminHost())->toBe(401);
});

it('ignores a forwarded host from a caller the configuration does not name', function (): void {
    applyTrustedProxies('10.0.0.0/8,172.16.0.0/12,192.168.0.0/16');

    expect(forwardedToAdminHost())->toBe(404);
});

it('ignores a forwarded host when nothing is trusted', function (): void {
    // An empty setting is the one an operator reaches by deleting the line.
    // It must mean "believe nobody", not "believe everybody".
    applyTrustedProxies('');

    expect(forwardedToAdminHost())->toBe(404);
});

it('trusts the calling address when the setting is a star', function (): void {
    applyTrustedProxies('*');

    expect(proxiesInForce())->toBe('*')
        ->and(forwardedToAdminHost())->toBe(401);
});
