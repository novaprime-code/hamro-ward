<?php

declare(strict_types=1);

namespace App\Modules\Staff\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Staff\Enums\RecusalScope;
use App\Modules\Staff\Exceptions\StaffAuthorityException;
use App\Modules\Staff\Models\Recusal;
use App\Modules\Staff\Models\StaffUser;

/**
 * Keeps one member of staff away from one subject (D-002 rule 4,
 * HW-E13-F01-T04).
 *
 * Either an operator admin adds it, or the person adds it to themselves.
 * The second is deliberate and is expected to be the common case: the person
 * who knows that the ward chair is their brother-in-law is the person
 * concerned, and a rule that can only be applied from above is a rule that
 * waits for somebody to notice.
 *
 * Adding the same subject twice is a no-op rather than an error, so a client
 * that retries does not have to tell a duplicate from a failure.
 */
final class AddRecusal
{
    public const ADDED = 'staff.recusal.added';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(
        StaffUser $actor,
        StaffUser $staff,
        RecusalScope $scope,
        string $scopeId,
        ?string $reason = null,
    ): Recusal {
        if (! $actor->isOperatorAdmin() && $actor->id !== $staff->id) {
            throw StaffAuthorityException::notOperatorAdmin();
        }

        return $staff->getConnection()->transaction(function () use ($actor, $staff, $scope, $scopeId, $reason): Recusal {
            $existing = Recusal::query()
                ->where('staff_user_id', $staff->id)
                ->where('scope', $scope->value)
                ->where('scope_id', $scopeId)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $recusal = Recusal::query()->create([
                'staff_user_id' => $staff->id,
                'scope' => $scope,
                'scope_id' => $scopeId,
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);

            /*
             * The scope and the id are in the trail; the reason is not. A
             * reason names the relative it is about, and that person never
             * agreed to be in this system at all.
             */
            $this->audit->central(
                ActorType::Staff,
                self::ADDED,
                'recusal',
                $recusal->id,
                [
                    'after' => [
                        'staff_user_id' => $staff->id,
                        'scope' => $scope->value,
                        'scope_id' => $scopeId,
                        'reason' => $reason === null ? null : '[redacted]',
                        'self_declared' => $actor->id === $staff->id,
                    ],
                ],
                actorId: $actor->id,
            );

            return $recusal;
        });
    }
}
