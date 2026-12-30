<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Exceptions;

use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A decision the state machine will not record, and why (FR-MOD-03,
 * FR-MOD-04, FR-MOD-06; D-002).
 *
 * These are refusals of staff actions, so unlike SubmissionRefused they are
 * read by somebody who can be told plainly what the rule is. Each carries its
 * own problem type: a moderator who is recused needs a different sentence
 * from one who forgot a reason code, and the queue screen (HW-E14-F01-T03)
 * will show them differently.
 *
 * 409 is the status for "the rule says not you, or not now" — a conflict
 * between what was asked and the state of the item or the actor. 422 is for a
 * decision that is malformed whoever sends it. The difference matters because
 * a 409 is sometimes fixed by a different person trying, and a 422 never is.
 */
final class ModerationRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extensions
     */
    private function __construct(
        private readonly string $type,
        private readonly string $title,
        private readonly int $status,
        string $detail,
        private readonly array $extensions = [],
    ) {
        parent::__construct($detail);
    }

    /**
     * FR-MOD-03. The one refusal that must never be overridable from a
     * screen: a recused moderator is recused.
     */
    public static function recused(): self
    {
        return new self(
            type: 'moderator-recused',
            title: 'You are recused from this item',
            status: 409,
            detail: 'You have a recusal covering this item, so you cannot decide it. Leave it for another moderator.',
        );
    }

    /**
     * D-002: moderation is a restricted role, and a restricted role needs a
     * declaration. The grant path already refuses an undeclared account the
     * role; this is the second lock, for the account that somehow holds it.
     */
    public static function needsDeclaration(): self
    {
        return new self(
            type: 'affiliation-not-declared',
            title: 'Affiliation not declared',
            status: 409,
            detail: 'Declare whether you have a political affiliation before moderating.',
        );
    }

    /**
     * D-002 rule 3 / FR-MOD-04: this person may not settle this item alone.
     * The body says which path is open instead, because the next action is
     * not obvious from the refusal — the moderator proposes, and somebody
     * else confirms.
     */
    public static function needsConfirmation(ModerationDecisionType $decision, string $because): self
    {
        return new self(
            type: 'needs-second-approval',
            title: 'This decision needs a second approver',
            status: 409,
            detail: "This decision needs confirming by another moderator ({$because}). Propose it instead, and somebody of a different affiliation or none will confirm it.",
            extensions: ['propose_instead_of' => $decision->value],
        );
    }

    /** A confirmation sent when nothing is waiting to be confirmed. */
    public static function nothingToConfirm(): self
    {
        return new self(
            type: 'no-pending-proposal',
            title: 'Nothing is waiting to be confirmed',
            status: 409,
            detail: 'This item has no proposal waiting for a second approver. Somebody may have decided it already.',
        );
    }

    /**
     * D-002 rule 3 again, from the other side: a confirmation that would not
     * mean anything. The proposer cannot confirm their own proposal, and
     * neither can somebody of the same declared affiliation.
     */
    public static function cannotConfirm(): self
    {
        return new self(
            type: 'cannot-confirm',
            title: 'You cannot confirm this proposal',
            status: 409,
            detail: 'A proposal is confirmed by somebody of a different affiliation or none, and never by the person who proposed it. On an appeal, one of the two has to be somebody who took no part in the refusal.',
        );
    }

    /** An item that has already been settled does not take a new decision. */
    public static function alreadyDecided(): self
    {
        return new self(
            type: 'item-already-decided',
            title: 'This item has already been decided',
            status: 409,
            detail: 'This item has been decided. Reopen it for review before deciding it again.',
        );
    }

    /** A proposal arriving while another is still waiting for an answer. */
    public static function proposalPending(): self
    {
        return new self(
            type: 'proposal-already-pending',
            title: 'A proposal is already waiting',
            status: 409,
            detail: 'This item already has a proposal waiting for a second approver. Confirm or decline that one first.',
        );
    }

    /** FR-MOD-06: a refusal always says why. */
    public static function needsAReasonCode(): self
    {
        return new self(
            type: 'reason-code-required',
            title: 'A reason is required',
            status: 422,
            detail: 'Refusing or flagging an item needs a reason code, so the person who sent it can be told why.',
        );
    }

    /** The escape hatch is only honest if it is explained. */
    public static function needsANote(): self
    {
        return new self(
            type: 'note-required',
            title: 'A note is required',
            status: 422,
            detail: 'The reason code "other" needs a note saying what the reason actually was.',
        );
    }

    /** A reason code on a decision that is not a refusal. */
    public static function reasonCodeNotAllowed(): self
    {
        return new self(
            type: 'reason-code-not-allowed',
            title: 'A reason code does not belong here',
            status: 422,
            detail: 'Only a refusal or a flag carries a reason code.',
        );
    }

    /** A proposal of something the two-person path does not cover. */
    public static function cannotBeProposed(ModerationDecisionType $decision): self
    {
        return new self(
            type: 'cannot-be-proposed',
            title: 'That decision cannot be proposed',
            status: 422,
            detail: "A proposal is for a decision that settles an item; \"{$decision->value}\" does not settle anything, so take it directly.",
        );
    }

    public static function correctionNotAccepted(): self
    {
        return new self(
            type: 'correction-not-accepted',
            title: 'This correction has not been accepted',
            status: 409,
            detail: 'Only an accepted correction can have a public note.',
        );
    }

    public static function noRecordForANote(): self
    {
        return new self(
            type: 'no-record-for-note',
            title: 'There is no record to put the note on',
            status: 409,
            detail: 'A public note goes on a ward page or a person page, and this correction is about neither.',
        );
    }

    public static function noteNeedsAnotherAuthor(): self
    {
        return new self(
            type: 'note-needs-another-author',
            title: 'Somebody else has to write this note',
            status: 409,
            detail: 'You have declared a political affiliation, so a colleague without one writes the public note.',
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
        );
    }

    /** The problem type, for tests and for logging. */
    public function type(): string
    {
        return $this->type;
    }
}
