<?php

declare(strict_types=1);

namespace App\Modules\Staff\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\AffiliationDeclaration;
use App\Modules\Staff\Models\StaffUser;

/**
 * A member of staff declares their own political affiliation, or declares
 * that they have none (docs/01 §8.2 rule 1, D-002, HW-E13-F01-T04).
 *
 * ONLY THEIR OWN. There is no path by which one person records another's
 * affiliation, not even an operator admin's — a declaration is a statement,
 * and a statement somebody else typed on your behalf is not one. An operator
 * admin reviews it; that is the whole of their part.
 *
 * Re-declaring replaces the row and CLEARS THE REVIEW. Someone who joins a
 * party after being cleared for the moderation queue has changed the fact the
 * clearance was given for, so the clearance goes with it and the operator
 * admin looks again.
 */
final class DeclareAffiliation
{
    public const DECLARED = 'staff.affiliation.declared';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>|null  $details  party_id, organization, role, since
     */
    public function handle(StaffUser $staff, bool $hasAffiliation, ?array $details = null): AffiliationDeclaration
    {
        if (! $staff->is_active) {
            throw StaffAuthorityException::inactive();
        }

        if ($hasAffiliation && ($details === null || $details === [])) {
            throw StaffAuthorityException::declarationNeedsDetails();
        }

        return $staff->getConnection()->transaction(function () use ($staff, $hasAffiliation, $details): AffiliationDeclaration {
            $existing = AffiliationDeclaration::query()
                ->where('staff_user_id', $staff->id)
                ->lockForUpdate()
                ->first();

            $declaration = $existing ?? new AffiliationDeclaration(['staff_user_id' => $staff->id]);

            $declaration->fill([
                'has_affiliation' => $hasAffiliation,
                'details' => $hasAffiliation ? $details : null,
                'declared_at' => now(),
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();

            /*
             * The trail records THAT a declaration was made and whether it
             * claims an affiliation. It never records what was declared:
             * audit_events is append-only and readable by more people than
             * the declaration itself is, so copying a party membership into
             * it would undo the point of encrypting the column (docs/05 §9.1
             * — encrypted fields appear as "[redacted]").
             */
            $this->audit->central(
                ActorType::Staff,
                self::DECLARED,
                'affiliation_declaration',
                $declaration->id,
                [
                    'after' => [
                        'has_affiliation' => $hasAffiliation,
                        'details' => $hasAffiliation ? '[redacted]' : null,
                        'replaced_a_previous_declaration' => $existing !== null,
                    ],
                ],
                actorId: $staff->id,
            );

            return $declaration;
        });
    }
}
