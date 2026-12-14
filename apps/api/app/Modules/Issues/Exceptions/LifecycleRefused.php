<?php

declare(strict_types=1);

namespace App\Modules\Issues\Exceptions;

use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A timeline step the platform will not record (FR-ISS-08).
 *
 * Two of them, and they are different mistakes: asking for the status the
 * report is already in, and trying to move the timeline of a report the
 * public cannot see.
 */
final class LifecycleRefused extends RuntimeException
{
    private function __construct(
        private readonly string $type,
        private readonly string $title,
        private readonly int $status,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    /**
     * The database says the same thing — `issue_status_events_is_a_change`
     * refuses a step from a status to itself — but a 409 with a sentence is a
     * better answer than a constraint violation, and a timeline full of
     * "acknowledged → acknowledged" would be noise on a public page.
     */
    public static function alreadyThere(LifecycleStatus $status): self
    {
        return new self(
            type: 'lifecycle-unchanged',
            title: 'The report is already at that status',
            status: 409,
            detail: "This report is already {$status->value}. A timeline step has to be a change.",
        );
    }

    public static function notApproved(ModerationState $state): self
    {
        return new self(
            type: 'lifecycle-needs-approval',
            title: 'The report is not published',
            status: 409,
            detail: "This report is {$state->value}, so it has no public timeline to move. Approve it first.",
        );
    }

    public function render(Request $request): JsonResponse
    {
        return Problem::response(
            type: $this->type,
            title: $this->title,
            status: $this->status,
            detail: $this->getMessage(),
        );
    }

    /** The problem type, for tests and for logging. */
    public function type(): string
    {
        return $this->type;
    }
}
