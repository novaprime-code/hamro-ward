<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserWard;
use App\Modules\Issues\Enums\ReportingScope;
use Illuminate\Support\Carbon;

/**
 * Whether this citizen may report about this ward, under the municipality's
 * reporting scope (FR-ACC-09, D-012, docs/12 §12.4).
 *
 * Separate from ReporterRelationshipSnapshot, which answers a different
 * question about the same two rows. The snapshot records what was TRUE — the
 * tie to the ward, for a moderator reading the report later, `visitor`
 * included, which is never by itself a reason to reject. This decides what is
 * ALLOWED. Collapsing them would make the moderator's context into a
 * permission check, and a `visitor` report is perfectly acceptable under
 * `any_ward`.
 *
 * Reads CENTRAL (`user_wards`): saved wards belong to the account, not to the
 * municipality. The ward id is the same value in both databases, which is
 * what makes the comparison possible with no cross-database join (D-014).
 *
 * The answer is a value rather than a boolean, because §12.4 rule 2 requires
 * the refusal to say WHICH of the two rules was not met and, for a cooldown,
 * when it clears. "You cannot report here" with no date is the kind of refusal
 * that makes a person think the product is broken.
 */
final class ReportingScopeGate
{
    /**
     * @param  string  $wardId  the ward's `admin_units.id`, the same in both databases
     */
    public function decide(
        User $user,
        string $wardId,
        ReportingScope $scope,
        int $cooldownHours,
        ?Carbon $now = null,
    ): ReportingScopeDecision {
        if (! $scope->requiresSavedWard()) {
            return ReportingScopeDecision::allowed();
        }

        /*
         * Every row for this ward, not the first: an account may save one
         * ward twice ("I live here" and "I work here"), and the cooldown is a
         * fact about how long this person has had ANY claim to the ward. The
         * earliest save is the one that decides — a second relationship added
         * today must not restart a cooldown the first one already served.
         */
        $saved = $user->wards()
            ->where('ward_id', $wardId)
            ->orderBy('created_at')
            ->get();

        $first = $saved->first();

        if (! $first instanceof UserWard) {
            return ReportingScopeDecision::notSaved();
        }

        if ($first->isPastCooldown($cooldownHours, $now)) {
            return ReportingScopeDecision::allowed();
        }

        return ReportingScopeDecision::inCooldown($first->usableFrom($cooldownHours));
    }
}
