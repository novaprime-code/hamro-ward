<?php

declare(strict_types=1);

namespace App\Modules\Staff\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\Recusal;
use App\Modules\Staff\Models\StaffUser;

/**
 * Lifts a recusal (HW-E13-F01-T04).
 *
 * OPERATOR ADMIN ONLY — unlike adding one, which the person may do for
 * themselves. The asymmetry is the whole point: taking on a restriction needs
 * nobody's permission, and taking one off is the move that would let somebody
 * reach the content D-002 kept them away from, so it needs the account that
 * answers for neutrality.
 *
 * The row is deleted rather than marked. Nothing reads a recusal as it stood
 * last month — the audit trail holds both the adding and the removal, with
 * who and when — and a table of lifted restrictions that still match on a
 * careless query is a worse failure than a deleted row.
 */
final class RemoveRecusal
{
    public const REMOVED = 'staff.recusal.removed';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(StaffUser $actor, Recusal $recusal): void
    {
        if (! $actor->isOperatorAdmin()) {
            throw StaffAuthorityException::notOperatorAdmin();
        }

        $recusal->getConnection()->transaction(function () use ($actor, $recusal): void {
            $this->audit->central(
                ActorType::Staff,
                self::REMOVED,
                'recusal',
                $recusal->id,
                [
                    'before' => [
                        'staff_user_id' => $recusal->staff_user_id,
                        'scope' => $recusal->scope->value,
                        'scope_id' => $recusal->scope_id,
                    ],
                ],
                actorId: $actor->id,
            );

            $recusal->delete();
        });
    }
}
