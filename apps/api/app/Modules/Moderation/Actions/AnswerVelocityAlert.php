<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Moderation\Enums\VelocityAlertState;
use App\Modules\Moderation\Models\ReportVelocityAlert;
use App\Modules\Staff\Models\StaffUser;
use Illuminate\Support\Facades\DB;

/**
 * A moderator's answer to an alert (`HW-E14-F05-T01`).
 *
 * Two answers, and the difference is what a later reader needs: acknowledged
 * means somebody has looked and the reports are being dealt with, dismissed
 * means the jump was ordinary for this ward. Neither touches a single report
 * — the reports are in the queue and are judged there, one at a time, as they
 * always were. Answering an alert is about the warning, not about the content
 * it warned of, which is why this is not a moderation decision and why
 * `VelocityAlertState` is not `ModerationState`.
 *
 * **The escalation is the per-tenant kill switch**, which is already built
 * (docs/12 §12.4) and is a deliberate separate act: pausing a municipality's
 * submissions is a decision with a reason and a confirmation behind it, not
 * something an alert should be able to do by itself.
 *
 * Answering an alert that is already answered is allowed and simply records
 * the newer answer: two moderators reaching for the same thing is a race the
 * rota will lose sometimes, and refusing the second with an error teaches
 * them to distrust the screen rather than to coordinate.
 */
final class AnswerVelocityAlert
{
    public const AUDIT_ANSWERED = 'moderation.velocity_alert.answered';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(
        ReportVelocityAlert $alert,
        StaffUser $staff,
        VelocityAlertState $answer,
        ?string $note = null,
    ): ReportVelocityAlert {
        if ($answer === VelocityAlertState::Open) {
            throw new \InvalidArgumentException('An alert cannot be answered by reopening it.');
        }

        $note = $note === null || trim($note) === '' ? null : trim($note);

        return DB::connection(config('tenancy.tenant_connection'))->transaction(
            function () use ($alert, $staff, $answer, $note): ReportVelocityAlert {
                $alert->state = $answer;
                $alert->answered_by = $staff->id;
                $alert->answered_at = now()->toImmutable();

                if ($note !== null) {
                    $alert->note = $note;
                }

                $alert->save();

                /*
                 * The note is not copied into the audit event. It is a
                 * moderator's own words, `audit_events` is append-only, and a
                 * second copy there would outlive the deletion of the alert
                 * it was about — the same reasoning the moderation decision
                 * audit gives (NFR-PRV-03).
                 */
                $this->audit->tenant(
                    actor: ActorType::Staff,
                    action: self::AUDIT_ANSWERED,
                    subjectType: 'report_velocity_alert',
                    subjectId: $alert->id,
                    changes: ['state' => $answer->value],
                    actorId: $staff->id,
                );

                return $alert->refresh();
            },
        );
    }
}
