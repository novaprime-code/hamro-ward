<?php

declare(strict_types=1);

namespace App\Modules\Staff\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Staff\Enums\TenantRole;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\StaffMembership;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Staff\Support\StaffAffiliation;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Gives a member of staff a role in one municipality (docs/12 §11.5).
 *
 * A change of role is a revocation and a grant, in one transaction, both
 * audited: the old row keeps saying what the person could do until now. The
 * same role granted twice is a no-op, not a second row.
 *
 * The two restricted roles, moderator and verifier, need an affiliation
 * declaration on file before they can be granted (D-002 rule 1,
 * HW-E13-F01-T04). Having declared an affiliation is NOT a bar — D-002 does
 * not exclude affiliated volunteers, it requires their approvals to be
 * confirmed across affiliations, which the moderation state machine enforces
 * at decision time (HW-E14-F01-T01). What is barred is holding one of these
 * roles while nobody knows the answer.
 */
final class GrantTenantRole
{
    public function __construct(
        private readonly RecordAuditEvent $audit,
        private readonly RevokeTenantRole $revoke,
        private readonly StaffAffiliation $affiliation,
    ) {}

    public function handle(StaffUser $actor, StaffUser $staff, Tenant $tenant, TenantRole $role): StaffMembership
    {
        if (! $actor->isOperatorAdmin()) {
            throw StaffAuthorityException::notOperatorAdmin();
        }

        if (! $staff->is_active) {
            throw StaffAuthorityException::inactive();
        }

        if ($role->isRestricted() && ! $this->affiliation->hasDeclared($staff)) {
            throw StaffAuthorityException::needsAffiliationDeclaration($role->value);
        }

        return $staff->getConnection()->transaction(function () use ($actor, $staff, $tenant, $role): StaffMembership {
            $live = $staff->memberships()->live()->where('tenant_id', $tenant->id)->lockForUpdate()->first();

            if ($live?->role === $role) {
                return $live;
            }

            if ($live !== null) {
                $this->revoke->handle($actor, $live);
            }

            $membership = StaffMembership::query()->create([
                'staff_user_id' => $staff->id,
                'tenant_id' => $tenant->id,
                'role' => $role,
                'granted_by' => $actor->id,
                'granted_at' => now(),
            ]);

            $this->audit->central(
                ActorType::Staff,
                'staff_membership.granted',
                'staff_membership',
                $membership->id,
                ['after' => ['staff_user_id' => $staff->id, 'tenant_id' => $tenant->id, 'role' => $role->value]],
                actorId: $actor->id,
            );

            return $membership;
        });
    }
}
