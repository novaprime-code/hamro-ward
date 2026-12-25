<?php

declare(strict_types=1);

namespace App\Modules\Issues\Exceptions;

use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A report the platform will not accept, and why (FR-ISS-01, FR-ISS-03,
 * FR-ISS-10; docs/12 §12.3).
 *
 * One exception with a problem type per reason, rather than a bare abort()
 * per refusal, because these are not interchangeable to the person who hit
 * one. "Verify your email", "reports are paused", and "you have reached
 * today's limit" each have a different thing to do next, and the report flow
 * shows a different screen for each (docs/09 §5.5). A client distinguishes
 * them by `type`, not by status: 403 covers two of them.
 *
 * Each refusal renders itself, so a new one cannot be added without its
 * problem document.
 */
final class SubmissionRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    private function __construct(
        private readonly string $type,
        private readonly string $title,
        private readonly int $status,
        string $detail,
        private readonly array $extensions = [],
        private readonly array $headers = [],
    ) {
        parent::__construct($detail);
    }

    /**
     * FR-ISS-10: the kill switch is on, platform-wide or for this
     * municipality. 503 rather than 403: the refusal is temporary and about
     * the service, not about this person or this report, and the form says so
     * ("New reports are paused for now. Existing reports are still visible.").
     */
    public static function paused(): self
    {
        return new self(
            type: 'submissions-paused',
            title: 'New reports are paused',
            status: 503,
            detail: 'New reports are paused for now. Existing reports are still visible. Try again later.',
            headers: ['Retry-After' => '3600'],
        );
    }

    /**
     * FR-ISS-01, docs/12 §12.3: reporting needs a verified address. 403, not
     * 401 — the session is valid, the account simply cannot do this yet, and
     * a 401 would send the web tier to the sign-in screen the citizen has
     * already been through.
     */
    public static function emailNotVerified(): self
    {
        return new self(
            type: 'email-not-verified',
            title: 'Email address not verified',
            status: 403,
            detail: 'Confirm your email address before sending a report. Check your inbox for the link.',
        );
    }

    /**
     * An account that is locked or pending deletion. Its own type rather than
     * the unverified one, because the citizen cannot fix this by opening
     * their inbox, and the screen must not tell them to.
     */
    public static function accountNotActive(): self
    {
        return new self(
            type: 'account-not-active',
            title: 'Account cannot send reports',
            status: 403,
            detail: 'This account cannot send reports. Contact support if you think that is wrong.',
        );
    }

    /**
     * FR-ACC-09, docs/12 §12.4 rule 2: this municipality accepts reports only
     * about wards the citizen has saved, and this ward is not one of them —
     * or is, but not for long enough yet.
     *
     * 403 and its own type, not the rate limit's 429: nothing about this
     * clears by waiting a few minutes, and the two things that do clear it —
     * saving the ward, or the cooldown passing — are different enough that
     * the flow shows a different action for each. `reason` says which, and
     * `available_from` is the date §12.4 insists the citizen be given rather
     * than left to guess.
     */
    public static function reportingScopeRestricted(string $reason, ?string $availableFrom, string $detail): self
    {
        return new self(
            type: 'reporting-scope-restricted',
            title: 'Reports here are limited to your saved wards',
            status: 403,
            detail: $detail,
            extensions: array_filter(
                ['reason' => $reason, 'available_from' => $availableFrom],
                static fn (?string $value): bool => $value !== null,
            ),
        );
    }

    /**
     * FR-ISS-03: a rate limit. `retry_after` is in the body as well as the
     * header because the screen says when the citizen may try again, and a
     * fetch wrapper that only reads JSON should not have to reach for headers
     * to render that sentence.
     *
     * `reason` names *which* limit, and `limit` how many it allows, because
     * `detail` is English and most of the people reading it are not reading
     * English (`D-106`). One type cannot carry five different sentences, and
     * the browser cannot translate a sentence — only a code and its numbers.
     * The four limits say materially different things: a ward limit is about
     * this ward, an account limit about this person, and a connection limit
     * about neither ("the person at this screen may not be the person who
     * spent it"), so collapsing them into one translated string would lose
     * the distinction the English already makes.
     */
    public static function rateLimited(
        string $detail,
        int $retryAfterSeconds,
        string $reason,
        ?int $limit = null,
    ): self {
        return new self(
            type: 'too-many-reports',
            title: 'Too many reports',
            status: 429,
            detail: $detail,
            extensions: array_filter(
                ['retry_after' => $retryAfterSeconds, 'reason' => $reason, 'limit' => $limit],
                static fn (int|string|null $value): bool => $value !== null,
            ),
            headers: ['Retry-After' => (string) $retryAfterSeconds],
        );
    }

    public function render(Request $request): JsonResponse
    {
        return Problem::response(
            type: $this->type,
            title: $this->title,
            status: $this->status,
            detail: $this->getMessage(),
            extensions: $this->extensions,
            headers: $this->headers,
        );
    }

    /** The problem type, for tests and for logging. */
    public function type(): string
    {
        return $this->type;
    }
}
