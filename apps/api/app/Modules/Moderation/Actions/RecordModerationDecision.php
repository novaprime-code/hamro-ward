<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\RejectionReason;
use App\Modules\Moderation\Exceptions\ModerationRefused;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Support\RecusalSubjects;
use App\Modules\Moderation\Support\SubjectState;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Staff\Support\StaffAffiliation;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use Illuminate\Support\Facades\DB;

/**
 * The moderation state machine (HW-E14-F01-T01; FR-MOD-02, FR-MOD-03,
 * FR-MOD-04, FR-MOD-06, D-002).
 *
 * Every change to what the public can see goes through here. That is the only
 * reason the rules can be trusted: a second entry point that wrote
 * `moderation_state` itself would not be recused from anything, would need no
 * reason code, and would leave no decision behind.
 *
 * The rules, in the order they are checked, and the order matters — a recused
 * moderator is told they are recused, not that they forgot a reason code:
 *
 *  1. The actor has declared an affiliation. Moderation is a restricted role
 *     (D-002), the grant path enforces the declaration, and this is the
 *     second lock in case an account holds the role from before the rule.
 *  2. The actor is not recused from this item (FR-MOD-03). Not overridable.
 *  3. The decision is well formed: a proposal proposes something that can be
 *     settled, a refusal carries a reason code, `other` carries a note.
 *  4. The item is in a state that takes this decision.
 *  5. An affiliated actor — or any actor on an item somebody marked
 *     restricted — may not SETTLE it alone (D-002 rule 3, FR-MOD-04). They
 *     propose, and somebody of a different affiliation or none confirms.
 *
 * One tenant transaction writes the decision, the item's mirrored state, the
 * subject's own state, the outbox event and the audit event. A decision
 * recorded without the state change, or a state change with no decision
 * behind it, are both silent and both unrecoverable afterwards.
 */
final class RecordModerationDecision
{
    /** Written to the tenant outbox when an item is settled. */
    public const DECIDED = 'moderation.decided';

    /** The audit action for any recorded decision. */
    public const AUDIT_DECIDED = 'moderation.decided';

    public function __construct(
        private readonly StaffAffiliation $affiliation,
        private readonly RecusalSubjects $subjects,
        private readonly SubjectState $subjectState,
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  ModerationDecisionType|null  $proposes  what a `request_second_approval` proposes
     *
     * @throws ModerationRefused
     */
    public function handle(
        ModerationItem $item,
        StaffUser $actor,
        ModerationDecisionType $decision,
        ?ModerationDecisionType $proposes = null,
        ?RejectionReason $reason = null,
        ?string $note = null,
    ): ModerationDecision {
        if (! $this->affiliation->hasDeclared($actor)) {
            throw ModerationRefused::needsDeclaration();
        }

        if ($this->affiliation->isRecusedFrom($actor, $this->subjects->for($item))) {
            throw ModerationRefused::recused();
        }

        $this->assertWellFormed($decision, $proposes, $reason, $note);

        $pending = $item->pendingProposal();

        $this->assertItemTakesIt($item, $decision, $pending);

        if ($decision->answersAProposal()) {
            // Narrowed by assertItemTakesIt, which refuses both of these
            // decisions when nothing is pending.
            assert($pending !== null);
            $this->assertMayConfirm($actor, $pending);
        }

        $this->assertMaySettleAlone($item, $actor, $decision);

        return DB::connection((string) config('tenancy.tenant_connection'))->transaction(
            fn (): ModerationDecision => $this->write($item, $actor, $decision, $proposes, $reason, $note, $pending),
        );
    }

    /**
     * Rule 3. The shape of the decision, which is the same whoever sends it
     * and whatever state the item is in.
     *
     * @throws ModerationRefused
     */
    private function assertWellFormed(
        ModerationDecisionType $decision,
        ?ModerationDecisionType $proposes,
        ?RejectionReason $reason,
        ?string $note,
    ): void {
        if ($decision === ModerationDecisionType::RequestSecondApproval) {
            if ($proposes === null || ! $proposes->settles()) {
                throw ModerationRefused::cannotBeProposed($proposes ?? $decision);
            }
        } elseif ($proposes !== null) {
            throw ModerationRefused::cannotBeProposed($decision);
        }

        /*
         * A proposal to reject needs its reason now, not when it is
         * confirmed. The confirmer is being asked whether THIS refusal, for
         * THIS reason, is right; "reject, reason to follow" is not a question
         * anybody can answer.
         */
        $needsReason = $decision->needsAReasonCode()
            || $proposes?->needsAReasonCode() === true;

        if ($needsReason && $reason === null) {
            throw ModerationRefused::needsAReasonCode();
        }

        if (! $needsReason && $reason !== null) {
            throw ModerationRefused::reasonCodeNotAllowed();
        }

        if ($reason?->needsANote() === true && trim((string) $note) === '') {
            throw ModerationRefused::needsANote();
        }
    }

    /**
     * Rule 4. Which decisions the item can take right now.
     *
     * While a proposal is waiting, a settling decision is refused — otherwise
     * the proposer could simply do the thing they were told to propose. What
     * stays open is answering the proposal, flagging, and `needs_review`.
     *
     * `needs_review` is the way out of a deadlock, and it has to exist: in a
     * small municipality there may be nobody of a different affiliation
     * available to confirm, and an item nobody can answer would otherwise sit
     * in the queue forever. Putting it back for review settles nothing and
     * publishes nothing — it withdraws the proposal by being newer than it —
     * so there is nothing to abuse.
     *
     * @throws ModerationRefused
     */
    private function assertItemTakesIt(
        ModerationItem $item,
        ModerationDecisionType $decision,
        ?ModerationDecision $pending,
    ): void {
        if ($decision->answersAProposal()) {
            if ($pending === null) {
                throw ModerationRefused::nothingToConfirm();
            }

            return;
        }

        if ($pending !== null) {
            $allowedWhileWaiting = [ModerationDecisionType::NeedsReview, ModerationDecisionType::Flag];

            if (! in_array($decision, $allowedWhileWaiting, true)) {
                throw ModerationRefused::proposalPending();
            }

            return;
        }

        if ($item->isOpen()) {
            return;
        }

        /*
         * A settled item is finished. Two ways back: reopen it for review, or
         * archive it — a report that was approved years ago and is no longer
         * worth showing is archived, not re-rejected.
         */
        $allowedWhenDecided = [ModerationDecisionType::NeedsReview, ModerationDecisionType::Archive];

        if (! in_array($decision, $allowedWhenDecided, true)) {
            throw ModerationRefused::alreadyDecided();
        }
    }

    /**
     * D-002 rule 3, from the confirmer's side: a confirmation only means
     * something if it comes from somebody of a different affiliation or none,
     * and never from the proposer.
     *
     * `declining` goes through the same gate as confirming, on purpose. A
     * colleague of the proposer who could not have confirmed the proposal
     * must not be able to kill it either — the point of the second pair of
     * eyes is that they are somebody else's eyes, whichever way they vote.
     *
     * @throws ModerationRefused
     */
    private function assertMayConfirm(StaffUser $actor, ModerationDecision $pending): void
    {
        $proposer = StaffUser::query()->find($pending->actor_staff_id);

        /*
         * A proposal whose proposer no longer exists cannot be confirmed:
         * "different affiliation from whom?" has no answer, and defaulting to
         * yes would make deleting an account a way to launder a proposal.
         * `needs_review` is still open, which is how such an item gets
         * unstuck.
         */
        if ($proposer === null || ! $this->affiliation->mayConfirm($actor, $proposer)) {
            throw ModerationRefused::cannotConfirm();
        }
    }

    /**
     * Rule 5 — the heart of D-002 in the moderation path.
     *
     * Two reasons a decision cannot be taken alone, and they are different
     * reasons: the DECIDER is affiliated, or the ITEM was marked as needing
     * two pairs of eyes whoever decides it.
     *
     * @throws ModerationRefused
     */
    private function assertMaySettleAlone(
        ModerationItem $item,
        StaffUser $actor,
        ModerationDecisionType $decision,
    ): void {
        if (! $decision->settles()) {
            return;
        }

        if ($item->is_restricted) {
            throw ModerationRefused::needsConfirmation($decision, 'this item is marked as restricted');
        }

        if ($this->affiliation->isAffiliated($actor)) {
            throw ModerationRefused::needsConfirmation($decision, 'you have declared a political affiliation');
        }
    }

    private function write(
        ModerationItem $item,
        StaffUser $actor,
        ModerationDecisionType $decision,
        ?ModerationDecisionType $proposes,
        ?RejectionReason $reason,
        ?string $note,
        ?ModerationDecision $pending,
    ): ModerationDecision {
        $record = ModerationDecision::query()->create([
            'moderation_item_id' => $item->id,
            'decision' => $decision,
            'proposes' => $proposes,
            'reason_code' => $reason,
            'note' => $note === null || trim($note) === '' ? null : trim($note),
            'actor_staff_id' => $actor->id,
        ]);

        $state = $this->resultingState($decision, $pending);

        if ($state !== null) {
            $item->state = $state;
            $item->save();

            $this->subjectState->apply($item, $state);

            /*
             * Central hears about settled items only. A proposal is internal
             * to the municipality's moderators, and publishing "somebody
             * proposed rejecting this" would put a half-made decision about a
             * citizen's report into an index.
             */
            $this->outbox->handle(self::DECIDED, $item->subject_type->value, $item->subject_id, [
                'moderation_item_id' => $item->id,
                'state' => $state->value,
                'ward_id' => $item->ward_id,
            ]);
        }

        /*
         * The audit event names the actor, the decision and the reason, in the
         * municipality whose data changed (FR-MOD-02, docs/05 §9.1). The note
         * is NOT copied: it is a moderator's own words about a citizen's
         * report, it lives in `moderation_decisions`, which is append-only
         * anyway, and a second copy in another append-only table would
         * outlive the deletion of the report it was about (NFR-PRV-03).
         */
        $this->audit->tenant(
            actor: ActorType::Staff,
            action: self::AUDIT_DECIDED,
            subjectType: $item->subject_type->value,
            subjectId: $item->subject_id,
            changes: [
                'moderation_item_id' => $item->id,
                'decision' => $decision->value,
                'proposes' => $proposes?->value,
                'reason_code' => $reason?->value,
                'has_note' => $note !== null && trim($note) !== '',
                'state' => $state?->value,
                'answered_proposal_by' => $decision->answersAProposal() ? $pending?->actor_staff_id : null,
            ],
            actorId: $actor->id,
        );

        return $record;
    }

    /**
     * Where the item lands. A confirmation has no outcome of its own: it
     * lands wherever the proposal it answered said, which is why the proposal
     * had to write down what it proposed.
     */
    private function resultingState(
        ModerationDecisionType $decision,
        ?ModerationDecision $pending,
    ): ?ModerationState {
        if ($decision === ModerationDecisionType::Confirm) {
            return $pending?->proposes?->resultingState();
        }

        return $decision->resultingState();
    }
}
