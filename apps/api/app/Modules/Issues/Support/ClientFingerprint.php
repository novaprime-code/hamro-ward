<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The anonymised client behind a report (NFR-PRV-02, docs/12 §12.3).
 *
 * A salted hash of address and user agent, with the salt rotating every 30
 * days. It answers one question — "is this the same client as an hour ago?" —
 * and is a rate-limit backstop and an abuse signal for moderators, never an
 * identity and never public (the Issue model hides the column).
 *
 * The rotation is what keeps it from becoming a permanent pseudonym for a
 * household: a window's hashes match each other and nothing else, so last
 * month's reports cannot be linked to this month's.
 *
 * WHAT THE ADDRESS ACTUALLY IS depends on the edge being configured
 * correctly. Visitors reach Laravel through the web tier, so the address here
 * is whatever X-Forwarded-For says, and that header is believed only from the
 * trusted proxy ranges (config/security.php). Were those ranges '*', this
 * would be a value chosen by the person it identifies — which is the reason
 * trustProxies was narrowed before any of this was written.
 */
final class ClientFingerprint
{
    public static function of(Request $request): string
    {
        return self::hash(
            (string) $request->ip(),
            (string) $request->userAgent(),
            Carbon::now(),
        );
    }

    /**
     * The address alone, under the same salt and window. For limits only: a
     * user agent is whatever the sender claims, so a cap keyed on the
     * fingerprint can be stepped round by claiming another one.
     */
    public static function ofAddress(Request $request): string
    {
        return self::hash((string) $request->ip(), '', Carbon::now());
    }

    /** Exposed for tests, which need to build a fingerprint for a past window. */
    public static function hash(string $address, string $userAgent, Carbon $at): string
    {
        $salt = (string) (config('issues.fingerprint.salt') ?? config('app.key'));

        return hash('sha256', implode('|', [
            self::window($at),
            $salt,
            $address,
            $userAgent,
        ]));
    }

    /**
     * Which 30-day window a moment falls in, counted from the Unix epoch.
     *
     * Counting from a fixed origin rather than from "30 days ago" is what
     * makes two requests in the same window agree: a sliding salt would give
     * every request its own and match nothing.
     */
    private static function window(Carbon $at): int
    {
        $days = max(1, (int) config('issues.fingerprint.rotation_days'));

        return intdiv($at->getTimestamp(), $days * 86400);
    }
}
