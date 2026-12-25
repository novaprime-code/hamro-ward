<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Accounts\Models\User;
use App\Modules\Issues\Exceptions\SubmissionRefused;
use App\Modules\Issues\Models\Issue;
use Illuminate\Cache\RateLimiter;

/**
 * How often one person, and one client, may report (FR-ISS-03, docs/12 §12.3).
 *
 * Three limits, counted in two different places, and the split is forced by
 * the architecture rather than chosen:
 *
 *   per ward, per day   counted in the municipality's OWN database. The rows
 *                       are there, the index (reporter_user_id, submitted_at)
 *                       is there, and the count is therefore exact and
 *                       survives anything that happens to the cache.
 *
 *   per user, per hour  counted in the CENTRAL cache. These limits span
 *   per user, per day   municipalities by definition — five reports in five
 *                       municipalities is five reports — and PostgreSQL will
 *                       not count rows across databases (D-010). The exact
 *                       count will become available when HW-E30-F03-T01 puts
 *                       a user's reports in a central index for "My reports";
 *                       until then the cache is the only place that can see
 *                       all of them at once.
 *
 *   per fingerprint     the same, and for the same reason.
 *
 * WHAT THE CACHE COSTS: flush Redis and the hourly and daily counters restart.
 * That is a real weakness and it is bounded — the per-ward limit and email
 * verification are both still in force, so the floor is three reports per
 * ward from a verified account — and it is the weaker half of a limit, not
 * the only one. Recording it here rather than discovering it during an
 * incident.
 *
 * Every refusal says when it clears. "Try again later" on a daily limit means
 * a citizen checking every ten minutes for an hour.
 */
final class IssueRateLimits
{
    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * @throws SubmissionRefused
     */
    public function assertWithinLimits(User $user, string $wardId, string $fingerprint): void
    {
        $this->assertWardLimit($user, $wardId);

        $perUser = (array) config('issues.per_user');
        $perFingerprint = (array) config('issues.per_fingerprint');

        $this->assertUnderCap(
            "issues:user:{$user->id}:hour",
            (int) $perUser['per_hour'],
            3600,
            'You have sent as many reports as an hour allows. You can send another in :minutes.',
            'account_hourly',
        );

        $this->assertUnderCap(
            "issues:user:{$user->id}:day",
            (int) $perUser['per_day'],
            86400,
            'You have sent as many reports as a day allows. You can send another in :hours.',
            'account_daily',
        );

        /*
         * The fingerprint caps are a backstop, and their message says less:
         * the person in front of the screen may not be the person who spent
         * the limit — that is the case these exist for — so it names the
         * connection rather than accusing them of anything.
         */
        $this->assertUnderCap(
            "issues:client:{$fingerprint}:hour",
            (int) $perFingerprint['per_hour'],
            3600,
            'Too many reports have come from this connection in the last hour. Try again in :minutes.',
            'connection_hourly',
        );

        $this->assertUnderCap(
            "issues:client:{$fingerprint}:day",
            (int) $perFingerprint['per_day'],
            86400,
            'Too many reports have come from this connection today. Try again in :hours.',
            'connection_daily',
        );
    }

    /**
     * Spends one of each limit. Called only after the report is committed:
     * counting an attempt that failed validation would let a typo use up a
     * citizen's day.
     */
    public function record(User $user, string $fingerprint): void
    {
        foreach ([
            ["issues:user:{$user->id}:hour", 3600],
            ["issues:user:{$user->id}:day", 86400],
            ["issues:client:{$fingerprint}:hour", 3600],
            ["issues:client:{$fingerprint}:day", 86400],
        ] as [$key, $window]) {
            $this->limiter->hit($key, $window);
        }
    }

    /**
     * The per-ward limit, from the municipality's own rows. Runs inside the
     * tenant connection, so the caller must have the tenant open.
     *
     * @throws SubmissionRefused
     */
    private function assertWardLimit(User $user, string $wardId): void
    {
        $max = (int) config('issues.per_ward_per_day');

        $since = now()->subDay();

        $recent = Issue::query()
            ->where('reporter_user_id', $user->id)
            ->where('ward_id', $wardId)
            ->where('submitted_at', '>', $since)
            ->orderBy('submitted_at')
            ->pluck('submitted_at');

        if ($recent->count() < $max) {
            return;
        }

        // When the oldest of the day's reports falls out of the window, this
        // citizen can report in this ward again — so say that, not "tomorrow".
        // The fallback covers a configured limit of zero, where there is no
        // oldest report and nothing clears.
        $clearsAt = $recent->first()?->addDay() ?? now()->addDay();
        $seconds = max(60, (int) $clearsAt->diffInSeconds(now(), absolute: true));

        throw SubmissionRefused::rateLimited(
            "You have sent {$max} reports about this ward today, which is the limit. You can send another in "
                .$this->inWords($seconds).'.',
            $seconds,
            'ward_daily',
            $max,
        );
    }

    /**
     * @throws SubmissionRefused
     */
    private function assertUnderCap(string $key, int $max, int $window, string $message, string $reason): void
    {
        if (! $this->limiter->tooManyAttempts($key, $max)) {
            return;
        }

        $seconds = max(60, (int) $this->limiter->availableIn($key));

        throw SubmissionRefused::rateLimited(
            str_replace(
                [':minutes', ':hours'],
                [$this->inWords($seconds), $this->inWords($seconds)],
                $message,
            ),
            $seconds,
            $reason,
            $max,
        );
    }

    /**
     * "about 40 minutes", "about 3 hours". Rounded on purpose: a citizen
     * reading "in 2,471 seconds" learns less than one reading "in about 40
     * minutes", and a number to the second invites a retry loop.
     */
    private function inWords(int $seconds): string
    {
        if ($seconds < 3600) {
            $minutes = max(1, (int) ceil($seconds / 60));

            return $minutes === 1 ? 'about a minute' : "about {$minutes} minutes";
        }

        $hours = max(1, (int) ceil($seconds / 3600));

        return $hours === 1 ? 'about an hour' : "about {$hours} hours";
    }
}
