<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Exceptions;

use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A correction the platform will not accept (FR-COR-02).
 *
 * There is one reason, and that is the point of this being short: a
 * correction has almost nothing to refuse it. It needs no account, no
 * verified address and no saved ward, and it is not gated on the submission
 * kill switch — that switch exists for a flood of reports about a ward
 * (FR-ISS-10, docs/12 §12.4), and a municipality that has paused reports
 * still wants to be told its ward office phone number is wrong. Everything
 * else that can go wrong is validation.
 *
 * The same shape as SubmissionRefused so a client that already handles one
 * handles the other: a `type` to branch on, a sentence to show, and the
 * retry in the body as well as the header.
 */
final class CorrectionRefused extends RuntimeException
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
     * `reason` names which limit, for the same reason SubmissionRefused
     * carries one (`D-106`): `detail` is English, and the page it lands on
     * is usually Nepali.
     */
    public static function rateLimited(string $detail, int $retryAfterSeconds, string $reason): self
    {
        return new self(
            type: 'too-many-corrections',
            title: 'Too many corrections',
            status: 429,
            detail: $detail,
            extensions: ['retry_after' => $retryAfterSeconds, 'reason' => $reason],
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
