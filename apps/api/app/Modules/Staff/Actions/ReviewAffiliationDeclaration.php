<?php

declare(strict_types=1);

namespace App\Modules\Staff\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\AffiliationDeclaration;
use App\Modules\Staff\Models\StaffUser;

/**
 * An operator admin records that they have read a declaration (D-002,
 * docs/05 §9).
 *
 * Reviewing is not approving: a declared affiliation is not a problem to be
 * cleared, and nothing about the review changes what the person may do. What
 * it records is that a human has seen the declaration and taken it into
 * account when assigning roles — the one part of D-002 that cannot be checked
 * by code, made visible so that an unreviewed declaration is obvious.
 */
final class ReviewAffiliationDeclaration
{
    public const REVIEWED = 'staff.affiliation.reviewed';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(StaffUser $actor, AffiliationDeclaration $declaration): AffiliationDeclaration
    {
        if (! $actor->isOperatorAdmin()) {
            throw StaffAuthorityException::notOperatorAdmin();
        }

        /*
         * Not your own. A review is the second person in a two-person rule,
         * and an operator admin signing off their own declaration is one
         * person twice.
         */
        if ($declaration->staff_user_id === $actor->id) {
            throw StaffAuthorityException::cannotReviewOwnDeclaration();
        }

        $declaration->fill(['reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();

        $this->audit->central(
            ActorType::Staff,
            self::REVIEWED,
            'affiliation_declaration',
            $declaration->id,
            ['after' => ['staff_user_id' => $declaration->staff_user_id, 'reviewed_by' => $actor->id]],
            actorId: $actor->id,
        );

        return $declaration;
    }
}
