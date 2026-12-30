<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Issues\Exceptions\ReaderActionRefused;
use Illuminate\Cache\RateLimiter;

/**
 * How often one client may flag or confirm (FR-ISS-13, FR-ISS-14).
 *
 * Counted in the central cache, like corrections and for the same reason: the
 * abuse is somebody working through many reports in many municipalities, and
 * one municipality's rows would not show it. What one client may do to ONE
 * report is not counted here at all — a unique index makes that once.
 *
 * The address is limited separately, per report, because a fingerprint is an
 * address AND a user agent, and a user agent is whatever the sender says it
 * is. Without it, one machine could confirm a report as often as it could
 * invent browsers. It is hashed with the same rotating salt, so the cache
 * holds no address.
 */
final class ReaderActionLimits
{
    public const FLAGS = 'flags';

    public const CONFIRMATIONS = 'confirmations';

    private const HOUR = 3600;

    private const DAY = 86400;

    public function __construct(private readonly RateLimiter $limiter) {}

    /** @throws ReaderActionRefused */
    public function assertWithinLimits(string $what, string $fingerprint, string $addressHash, string $issueId): void
    {
        foreach ($this->caps($what, $fingerprint, $addressHash, $issueId) as [$key, $max, , $reason]) {
            if ($this->limiter->tooManyAttempts($key, $max)) {
                throw ReaderActionRefused::rateLimited($what, $reason, $this->limiter->availableIn($key));
            }
        }
    }

    /** Spends one of each. Called only after the row is committed. */
    public function record(string $what, string $fingerprint, string $addressHash, string $issueId): void
    {
        foreach ($this->caps($what, $fingerprint, $addressHash, $issueId) as [$key, , $window]) {
            $this->limiter->hit($key, $window);
        }
    }

    /** @return list<array{string, int, int, string}> key, cap, window, reason */
    private function caps(string $what, string $fingerprint, string $addressHash, string $issueId): array
    {
        /** @var array{per_client_per_hour: int, per_client_per_day: int, per_address_per_report: int} $limits */
        $limits = (array) config("issues.{$what}");

        return [
            ["{$what}:client:{$fingerprint}:hour", $limits['per_client_per_hour'], self::HOUR, 'connection_hourly'],
            ["{$what}:client:{$fingerprint}:day", $limits['per_client_per_day'], self::DAY, 'connection_daily'],
            ["{$what}:address:{$addressHash}:{$issueId}", $limits['per_address_per_report'], self::DAY, 'connection_daily'],
        ];
    }
}
