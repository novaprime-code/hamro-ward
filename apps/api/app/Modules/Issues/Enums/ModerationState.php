<?php

declare(strict_types=1);

namespace App\Modules\Issues\Enums;

/**
 * Where a report is in moderation (docs/05 §6.2). Separate from LifecycleStatus: whether the public may see a report and what happened to the problem are different questions.
 */
enum ModerationState: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case NeedsReview = 'needs_review';
    case Flagged = 'flagged';
    case Archived = 'archived';

    /**
     * Whether the public may see a report in this state (HW-E30-F03-T01).
     *
     * The query-side twin is ApprovedIssues, which filters on `Approved` and
     * nothing else; this asks the same rule of one row rather than of a table,
     * for the one caller that holds a state without a query — a citizen's own
     * list, which is built from central's index and has no tenant row to ask.
     *
     * Written as a match with every case named, no default: a state added
     * later fails to compile here rather than quietly joining the hidden
     * side, which is the error that would be noticed last.
     */
    public function isPubliclyVisible(): bool
    {
        return match ($this) {
            self::Approved => true,
            self::Pending,
            self::Rejected,
            self::NeedsReview,
            self::Flagged,
            self::Archived => false,
        };
    }
}
