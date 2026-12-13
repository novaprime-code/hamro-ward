<?php

declare(strict_types=1);

namespace App\Modules\Staff\Exceptions;

use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A staff action refused for want of authority, or for a rule in D-002
 * (docs/01 §8.2).
 *
 * It renders itself as RFC 9457 problem+json (docs/06 §16), like the
 * submission refusals do, so that a staff screen can tell "not with your
 * role" from "declare your affiliation first" without parsing prose. Until
 * this class had HTTP callers it threw plain and surfaced as a 500; the named
 * constructors below are the same ones, now each carrying what it means.
 *
 * 403 is for the actor lacking standing. 422 is for a request that a
 * different actor could not have made work either.
 */
final class StaffAuthorityException extends RuntimeException
{
    private function __construct(
        string $message,
        private readonly string $type,
        private readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function notOperatorAdmin(): self
    {
        return new self(
            'Only an operator admin can do this.',
            'staff-not-operator-admin',
            403,
        );
    }

    public static function inactive(): self
    {
        return new self(
            'An inactive staff account cannot be given a membership.',
            'staff-account-inactive',
            422,
        );
    }

    public static function declarationNeedsDetails(): self
    {
        return new self(
            'A declared affiliation has to say which party or organization it is.',
            'affiliation-details-required',
            422,
        );
    }

    public static function cannotReviewOwnDeclaration(): self
    {
        return new self(
            'An operator admin cannot review their own affiliation declaration.',
            'affiliation-self-review',
            422,
        );
    }

    /**
     * D-002 rule 1 and rule 3 together: moderation and verification go to
     * people whose affiliation is known one way or the other, so the
     * declaration comes before the role rather than after it.
     */
    public static function needsAffiliationDeclaration(string $role): self
    {
        return new self(
            "The {$role} role needs an affiliation declaration on file first (D-002).",
            'affiliation-declaration-required',
            422,
        );
    }

    public function render(Request $request): JsonResponse
    {
        return Problem::response(
            $this->type,
            $this->status === 403 ? 'Not allowed' : 'Cannot be done',
            $this->status,
            $this->getMessage(),
        );
    }
}
