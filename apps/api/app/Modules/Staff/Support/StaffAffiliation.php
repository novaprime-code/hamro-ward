<?php

declare(strict_types=1);

namespace App\Modules\Staff\Support;

use App\Modules\Staff\Models\AffiliationDeclaration;
use App\Modules\Staff\Models\Recusal;
use App\Modules\Staff\Models\StaffUser;

/**
 * The D-002 questions, asked in one place (docs/01 §8.2, HW-E13-F01-T04).
 *
 * Three of them, and the moderation state machine asks all three
 * (HW-E14-F01-T01):
 *
 *   hasDeclared()   may this person hold a restricted role at all?
 *   isAffiliated()  does their decision need a second pair of eyes?
 *   isRecusedFrom() may they touch THIS item?
 *   mayConfirm()    is this second person's confirmation worth anything?
 *
 * Nothing here is cached. These are small central queries on an admin-host
 * request that is already doing more work than this, and a cached "is
 * affiliated" that is one request stale is a cached answer to a neutrality
 * question — which is the one kind of staleness this project cannot explain
 * to anybody afterwards.
 */
final class StaffAffiliation
{
    public function declarationFor(StaffUser $staff): ?AffiliationDeclaration
    {
        return AffiliationDeclaration::query()
            ->where('staff_user_id', $staff->id)
            ->first();
    }

    public function hasDeclared(StaffUser $staff): bool
    {
        return AffiliationDeclaration::query()
            ->where('staff_user_id', $staff->id)
            ->exists();
    }

    /**
     * Declared an affiliation. A person who has not declared at all is NOT
     * reported as unaffiliated here — that is `hasDeclared()`'s question, and
     * conflating the two would let an undeclared account act as though it had
     * been cleared.
     */
    public function isAffiliated(StaffUser $staff): bool
    {
        return AffiliationDeclaration::query()
            ->where('staff_user_id', $staff->id)
            ->where('has_affiliation', true)
            ->exists();
    }

    /**
     * @param  array<string, list<string>>  $subjects  scope value => related ids
     */
    public function isRecusedFrom(StaffUser $staff, array $subjects): bool
    {
        return Recusal::query()
            ->where('staff_user_id', $staff->id)
            ->matchingAny($subjects)
            ->exists();
    }

    /**
     * Whether `$confirmer` can be the cross-affiliation confirmation for a
     * decision by `$decider` (D-002 rule 3: "confirmation by someone of a
     * different affiliation or no affiliation").
     *
     * It FAILS CLOSED. An unaffiliated confirmer always counts. An affiliated
     * one counts only when both declarations name a party and the parties
     * differ: anything less certain — a declaration that names an
     * organisation but no party, a missing declaration on either side — is
     * treated as possibly the same affiliation, and the answer is no. The
     * cost of being wrong in the strict direction is that somebody has to
     * find a third moderator; in the other direction it is two members of the
     * same party approving each other's work, which is the thing D-002 exists
     * to prevent.
     */
    public function mayConfirm(StaffUser $confirmer, StaffUser $decider): bool
    {
        if ($confirmer->id === $decider->id) {
            return false;
        }

        if (! $this->hasDeclared($confirmer)) {
            return false;
        }

        if (! $this->isAffiliated($confirmer)) {
            return true;
        }

        $confirmerParty = $this->partyOf($confirmer);
        $deciderParty = $this->partyOf($decider);

        return $confirmerParty !== null
            && $deciderParty !== null
            && $confirmerParty !== $deciderParty;
    }

    /**
     * The declared party id, or null when there is no declaration, no
     * affiliation, or an affiliation that named no party.
     */
    private function partyOf(StaffUser $staff): ?string
    {
        $declaration = $this->declarationFor($staff);

        if ($declaration === null || ! $declaration->has_affiliation) {
            return null;
        }

        $party = $declaration->details['party_id'] ?? null;

        return is_string($party) && $party !== '' ? $party : null;
    }
}
