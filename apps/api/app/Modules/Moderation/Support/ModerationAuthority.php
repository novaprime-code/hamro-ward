<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Support;

use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Staff\Support\StaffAffiliation;

/**
 * What one member of staff may do with one item, asked once
 * (`HW-E14-F01-T03`; FR-MOD-03, FR-MOD-04, D-002).
 *
 * The state machine asks these questions to refuse, in order, with a reason.
 * The review screen asks the same questions to decide which buttons to show.
 * THEY MUST BE THE SAME QUESTIONS: a screen that offers "Approve" where the
 * action will refuse it teaches moderators that the rules are arbitrary, and
 * a screen that hides it where the action would allow it quietly shrinks who
 * can work the queue. So both read this class, rather than each implementing
 * D-002 from the requirement.
 *
 * `summary()` is the shape the API returns. It is derived from the same
 * predicates the action calls, in the same order, so the only way for the two
 * to disagree is for somebody to add a rule to the action and not to the
 * predicates — which is why the predicates are here and not inlined there.
 */
final class ModerationAuthority
{
    public function __construct(
        private readonly StaffAffiliation $affiliation,
        private readonly RecusalSubjects $subjects,
    ) {}

    /** D-002: moderating is a restricted role, and that needs a declaration. */
    public function hasDeclared(StaffUser $staff): bool
    {
        return $this->affiliation->hasDeclared($staff);
    }

    public function isAffiliated(StaffUser $staff): bool
    {
        return $this->affiliation->isAffiliated($staff);
    }

    /** FR-MOD-03, through the item's ward and that ward's current seats. */
    public function isRecusedFrom(ModerationItem $item, StaffUser $staff): bool
    {
        return $this->affiliation->isRecusedFrom($staff, $this->subjects->for($item));
    }

    /**
     * Why this person may not settle this item alone, or null if they may.
     *
     * Three different reasons, and the wording matters to whoever reads the
     * refusal: the item was marked as needing two pairs of eyes, the person
     * deciding has declared an affiliation, or the item is an appeal against
     * something they decided themselves (`D-127`).
     */
    public function mustBeConfirmed(ModerationItem $item, StaffUser $staff): ?string
    {
        if ($item->is_restricted) {
            return 'this item is marked as restricted';
        }

        if ($this->affiliation->isAffiliated($staff)) {
            return 'you have declared a political affiliation';
        }

        if (in_array($staff->id, $this->whoRefused($item->id), true)) {
            return 'you took part in the refusal that is being appealed';
        }

        return null;
    }

    /**
     * Whether this person's confirmation of that proposal would mean
     * anything (D-002 rule 3).
     *
     * A proposal whose proposer no longer exists cannot be confirmed:
     * "different affiliation from whom?" has no answer, and defaulting to yes
     * would make deleting an account a way to launder a proposal.
     *
     * On an appeal, two people who both took part in the refusal cannot
     * answer it between them (`D-127`): at least one of the two has to be new.
     */
    public function mayConfirm(StaffUser $staff, ModerationDecision $proposal): bool
    {
        $proposer = StaffUser::query()->find($proposal->actor_staff_id);

        if ($proposer === null || ! $this->affiliation->mayConfirm($staff, $proposer)) {
            return false;
        }

        $refusedBy = $this->whoRefused($proposal->moderation_item_id);

        return ! (in_array($staff->id, $refusedBy, true) && in_array($proposer->id, $refusedBy, true));
    }

    /**
     * Who took part in the refusal this item is an appeal against. Empty when
     * nobody has appealed, which is nearly always.
     *
     * @return list<string>
     */
    private function whoRefused(string $itemId): array
    {
        return IssueAppeal::query()->where('moderation_item_id', $itemId)->first()->refused_by ?? [];
    }

    /**
     * What the review screen needs to know, in one answer (FR-MOD-04).
     *
     * `may_decide` is the headline: can this person settle this item by
     * themselves right now. Everything else explains why not, because a
     * button that is simply missing is the kind of thing moderators work
     * around by asking a colleague to click it.
     *
     * @return array{
     *     has_declared: bool,
     *     recused: bool,
     *     may_decide: bool,
     *     needs_confirmation: bool,
     *     needs_confirmation_because: string|null,
     *     awaiting_confirmation: bool,
     *     proposed: string|null,
     *     proposed_by_me: bool,
     *     may_confirm: bool,
     * }
     */
    public function summary(ModerationItem $item, StaffUser $staff): array
    {
        $declared = $this->hasDeclared($staff);
        $recused = $declared && $this->isRecusedFrom($item, $staff);
        $because = $this->mustBeConfirmed($item, $staff);
        $proposal = $item->pendingProposal();

        $blocked = ! $declared || $recused;

        return [
            'has_declared' => $declared,
            'recused' => $recused,
            'may_decide' => ! $blocked && $because === null && $proposal === null && $item->isOpen(),
            'needs_confirmation' => $because !== null,
            'needs_confirmation_because' => $because,
            'awaiting_confirmation' => $proposal !== null,
            'proposed' => $proposal?->proposes?->value,
            'proposed_by_me' => $proposal?->actor_staff_id === $staff->id,
            'may_confirm' => ! $blocked && $proposal !== null && $this->mayConfirm($staff, $proposal),
        ];
    }

    /**
     * Which decisions this person could send for this item right now, as the
     * state machine would judge them. The screen renders exactly these.
     *
     * @return list<string>
     */
    public function availableDecisions(ModerationItem $item, StaffUser $staff): array
    {
        if (! $this->hasDeclared($staff) || $this->isRecusedFrom($item, $staff)) {
            return [];
        }

        $proposal = $item->pendingProposal();

        if ($proposal !== null) {
            $answers = $this->mayConfirm($staff, $proposal)
                ? [ModerationDecisionType::Confirm, ModerationDecisionType::DeclineConfirmation]
                : [];

            // Review and flagging stay open to anybody: neither settles the
            // item, and review is what unsticks a proposal nobody can answer.
            return array_map(
                static fn (ModerationDecisionType $decision): string => $decision->value,
                [...$answers, ModerationDecisionType::NeedsReview, ModerationDecisionType::Flag],
            );
        }

        $settling = $item->isOpen()
            ? [ModerationDecisionType::Approve, ModerationDecisionType::Reject, ModerationDecisionType::Archive]
            : [ModerationDecisionType::Archive];

        if ($this->mustBeConfirmed($item, $staff) !== null) {
            $settling = [ModerationDecisionType::RequestSecondApproval];
        }

        $open = $item->isOpen()
            ? [ModerationDecisionType::NeedsReview, ModerationDecisionType::Flag]
            : [ModerationDecisionType::NeedsReview];

        return array_map(
            static fn (ModerationDecisionType $decision): string => $decision->value,
            [...$settling, ...$open],
        );
    }
}
