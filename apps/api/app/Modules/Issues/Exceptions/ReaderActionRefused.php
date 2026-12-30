<?php

declare(strict_types=1);

namespace App\Modules\Issues\Exceptions;

use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A flag or a confirmation over its limit (FR-ISS-13, FR-ISS-14).
 *
 * The one thing that refuses either: neither needs an account, so there is no
 * account to be unverified or locked. `reason` names which limit, because the
 * page writes its own sentence in the reader's language (`D-106`).
 */
final class ReaderActionRefused extends RuntimeException
{
    private function __construct(
        private readonly string $type,
        private readonly string $title,
        private readonly string $reason,
        private readonly int $retryAfterSeconds,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    /** @param  string  $what  `flags` or `confirmations` */
    public static function rateLimited(string $what, string $reason, int $retryAfterSeconds): self
    {
        return new self(
            type: "too-many-{$what}",
            title: "Too many {$what}",
            reason: $reason,
            retryAfterSeconds: $retryAfterSeconds,
            detail: "Too many {$what} have come from this connection. Try again later.",
        );
    }

    public function render(Request $request): JsonResponse
    {
        return Problem::response(
            type: $this->type,
            title: $this->title,
            status: 429,
            detail: $this->getMessage(),
            extensions: ['retry_after' => $this->retryAfterSeconds, 'reason' => $this->reason],
            headers: ['Retry-After' => (string) $this->retryAfterSeconds],
        );
    }
}
