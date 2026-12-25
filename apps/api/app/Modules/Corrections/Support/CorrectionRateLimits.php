<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Support;

use App\Modules\Corrections\Exceptions\CorrectionRefused;
use Illuminate\Cache\RateLimiter;

/**
 * How often one client, and one account, may send a correction
 * (FR-COR-02, HW-E15-F01-T01).
 *
 * All of these are counted in the CENTRAL cache rather than in the
 * municipality's rows, which is the opposite of the per-ward report limit and
 * is the right way round here: a correction is about a page, a reader moves
 * between municipalities while reading, and somebody working through every
 * municipality's pages leaving the same text is the abuse this is for. A
 * count held in one municipality's table would not see them.
 *
 * It costs what IssueRateLimits' cache half costs, and the note there applies
 * unchanged: flush the cache and these counters restart. The floor underneath
 * is Turnstile and the moderation queue — nothing a correction says reaches a
 * reader without a moderator acting on it, so the damage a spent limit lets
 * through is a moderator's time rather than anything public.
 *
 * Every refusal says when it clears, because "try again later" on a daily
 * limit means somebody checking every ten minutes for an hour.
 */
final class CorrectionRateLimits
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @throws CorrectionRefused
     */
    public function assertWithinLimits(?string $userId, string $fingerprint): void
    {
        $perFingerprint = (array) config('corrections.per_fingerprint');

        $this->assertUnderCap(
            "corrections:client:{$fingerprint}:hour",
            (int) $perFingerprint['per_hour'],
            3600,
            'Several corrections have already come from this connection in the last hour. You can send another in :minutes.',
            'connection_hourly',
        );

        $this->assertUnderCap(
            "corrections:client:{$fingerprint}:day",
            (int) $perFingerprint['per_day'],
            86400,
            'Several corrections have already come from this connection today. You can send another in :hours.',
            'connection_daily',
        );

        if ($userId !== null) {
            $this->assertUnderCap(
                "corrections:user:{$userId}:day",
                (int) ((array) config('corrections.per_user'))['per_day'],
                86400,
                'You have sent as many corrections as a day allows. You can send another in :hours.',
                'account_daily',
            );
        }
    }

    /**
     * Spends one of each. Called only after the correction is committed: a
     * submission that failed validation must not cost somebody their hour.
     */
    public function record(?string $userId, string $fingerprint): void
    {
        $keys = [
            ["corrections:client:{$fingerprint}:hour", 3600],
            ["corrections:client:{$fingerprint}:day", 86400],
        ];

        if ($userId !== null) {
            $keys[] = ["corrections:user:{$userId}:day", 86400];
        }

        foreach ($keys as [$key, $window]) {
            $this->limiter->hit($key, $window);
        }
    }

    /**
     * @throws CorrectionRefused
     */
    private function assertUnderCap(string $key, int $max, int $window, string $message, string $reason): void
    {
        if (! $this->limiter->tooManyAttempts($key, $max)) {
            return;
        }

        $seconds = $this->limiter->availableIn($key);

        throw CorrectionRefused::rateLimited(
            detail: str_replace(
                [':minutes', ':hours'],
                [$this->inMinutes($seconds), $this->inHours($seconds)],
                $message,
            ),
            retryAfterSeconds: $seconds,
            reason: $reason,
        );
    }

    private function inMinutes(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return $minutes === 1 ? 'a minute' : "{$minutes} minutes";
    }

    private function inHours(int $seconds): string
    {
        $hours = max(1, (int) ceil($seconds / 3600));

        return $hours === 1 ? 'an hour' : "{$hours} hours";
    }
}
