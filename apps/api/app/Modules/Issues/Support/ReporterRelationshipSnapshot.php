<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Accounts\Models\User;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Tenancy\Models\Tenant;

/**
 * The reporter's tie to the ward, as it was at the moment they reported
 * (docs/12 §12.3).
 *
 * A SNAPSHOT, not a lookup. Saved wards change: someone moves, removes a
 * ward, or adds one later. A moderator reading a report next month needs to
 * know what was true when it was sent, and a join to `user_wards` would
 * quietly rewrite that history — including turning a resident's report into a
 * visitor's after they tidied up their account.
 *
 * `visitor` is not a lesser report. It is the honest value for someone
 * reporting a broken streetlight in a ward they were passing through, which
 * `any_ward` exists to allow (§12.3: never public, never by itself a reason
 * to reject).
 *
 * Saved wards live in CENTRAL (`user_wards`), the ward row in the tenant;
 * both name the same `admin_units.id`, which is what makes this comparison
 * possible without a cross-database join.
 */
final class ReporterRelationshipSnapshot
{
    public function for(User $user, Tenant $tenant, TenantAdminUnit $ward): ReporterRelationship
    {
        $saved = $user->wards()
            ->where('ward_id', $ward->id)
            ->orderByDesc('is_primary')
            ->orderBy('created_at')
            ->first();

        if ($saved === null) {
            return ReporterRelationship::Visitor;
        }

        /*
         * An account may save one ward twice — "I live here" and "I work
         * here" are both true of the same place — so pick one: the primary
         * first, otherwise the oldest. Which one is a moderator's context,
         * and the strongest claim to the ward is the most useful of the two.
         */
        return ReporterRelationship::from($saved->relationship->value);
    }
}
