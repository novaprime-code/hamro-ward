<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Enums;

use App\Modules\Issues\Enums\ModerationState;

/**
 * What a moderator did (docs/05 §8.2).
 *
 * Eight kinds, and they are not all the same shape:
 *
 *   approve / reject / archive   settle the item on their own, where the
 *                                decider is allowed to settle it alone;
 *   needs_review / flag          keep it open and move the work along;
 *   request_second_approval      proposes one of the first three and settles
 *                                nothing, carrying what it proposes;
 *   confirm                      agrees with a pending proposal, and the item
 *                                lands wherever that proposal said;
 *   decline_confirmation         does not agree, and the item goes back into
 *                                the queue for a third look.
 *
 * The two-person path exists for D-002 rule 3: an affiliated person's
 * decision needs confirmation by somebody of a different affiliation or none.
 */
enum ModerationDecisionType: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case NeedsReview = 'needs_review';
    case Flag = 'flag';
    case Archive = 'archive';
    case RequestSecondApproval = 'request_second_approval';
    case Confirm = 'confirm';
    case DeclineConfirmation = 'decline_confirmation';

    /**
     * The state the subject lands in, or null for a decision whose outcome is
     * not its own: a proposal settles nothing, and a confirmation lands
     * wherever the proposal it answers said.
     */
    public function resultingState(): ?ModerationState
    {
        return match ($this) {
            self::Approve => ModerationState::Approved,
            self::Reject => ModerationState::Rejected,
            self::Archive => ModerationState::Archived,
            self::Flag => ModerationState::Flagged,
            // Both put the item back in front of a moderator. A declined
            // confirmation is not a rejection of the report — two people
            // disagreed, and the report has still not been decided.
            self::NeedsReview, self::DeclineConfirmation => ModerationState::NeedsReview,
            self::RequestSecondApproval, self::Confirm => null,
        };
    }

    /**
     * Settles the item: the public either sees it or never will. These are
     * the decisions the two-person path applies to.
     *
     * `flag` and `needs_review` are deliberately not among them. Neither
     * ends anything — they say "somebody else look at this" — so requiring a
     * second pair of eyes for them would mean two people to ask for a second
     * pair of eyes.
     *
     * `reject` is here as much as `approve`. An affiliated moderator quietly
     * refusing a report about their own party's ward is the abuse D-002 is
     * most worried about, and a rule that guarded only publication would
     * leave exactly that open.
     */
    public function settles(): bool
    {
        return match ($this) {
            self::Approve, self::Reject, self::Archive => true,
            default => false,
        };
    }

    /** FR-MOD-06: a refusal always says why. */
    public function needsAReasonCode(): bool
    {
        return match ($this) {
            self::Reject, self::Flag, self::DeclineConfirmation => true,
            default => false,
        };
    }

    /** Whether this decision, taken on its own, publishes the subject. */
    public function publishes(): bool
    {
        return $this === self::Approve;
    }

    /** Answers a pending `request_second_approval`, either way. */
    public function answersAProposal(): bool
    {
        return $this === self::Confirm || $this === self::DeclineConfirmation;
    }
}
