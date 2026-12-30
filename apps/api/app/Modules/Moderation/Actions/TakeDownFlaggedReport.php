<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\ContentFlag;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Support\SubjectState;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;

/**
 * Upholding a flag takes the report off the public site and puts it back in
 * front of a moderator (`HW-E11-F03-T02`; docs/06 §13: approved ──flag──▶
 * flagged ──approve / reject / archive──▶ …).
 *
 * It does not reject the report. Whether a drain is still blocked is a
 * different question from whether its description names somebody's child, and
 * the report's own item is where the first is decided, with its own reason.
 *
 * Called by RecordModerationDecision inside its transaction, after every rule
 * about who may decide has been applied to the flag. Those cover the report
 * too: a flag's item carries the report's ward, which is all a recusal looks
 * at. The step is written to the REPORT's decision log as well, so that its
 * history explains why it went, without anybody having to find the flag.
 */
final class TakeDownFlaggedReport
{
    public function __construct(
        private readonly EnqueueModerationItem $enqueue,
        private readonly SubjectState $subjectState,
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(ModerationItem $flagItem, StaffUser $actor): void
    {
        $flag = ContentFlag::query()->findOrFail($flagItem->subject_id);
        $issue = Issue::query()->whereKey($flag->subject_id)->lockForUpdate()->firstOrFail();

        // Already down: somebody ruled on the report itself in the meantime,
        // and an older question must not reopen their answer.
        if ($issue->moderation_state !== ModerationState::Approved) {
            return;
        }

        $item = $this->enqueue->handle(
            subject: ModerationSubject::Issue,
            subjectId: $issue->id,
            wardId: $issue->ward_id,
        );

        $reason = $flag->reason->asRejectionReason();

        ModerationDecision::query()->create([
            'moderation_item_id' => $item->id,
            'decision' => ModerationDecisionType::Flag,
            'reason_code' => $reason,
            // Written here rather than copied from the flag's decision, so
            // that the row reads on its own in the report's history.
            'note' => "A reader's flag was upheld ({$flag->reason->value}).",
            'actor_staff_id' => $actor->id,
        ]);

        // A fresh target: the first one was met or missed when the report was
        // first published, and is not what this wait is measured against.
        $item->state = ModerationState::Flagged;
        $item->due_at = now()->addHours((int) config('moderation.turnaround_hours.issues', 24));
        $item->save();

        $this->subjectState->apply($item, ModerationState::Flagged);

        $this->outbox->handle(RecordModerationDecision::DECIDED, 'issue', $issue->id, [
            'moderation_item_id' => $item->id,
            'state' => ModerationState::Flagged->value,
            'ward_id' => $item->ward_id,
        ]);

        $this->audit->tenant(
            actor: ActorType::Staff,
            action: RecordModerationDecision::AUDIT_DECIDED,
            subjectType: 'issue',
            subjectId: $issue->id,
            changes: [
                'moderation_item_id' => $item->id,
                'decision' => ModerationDecisionType::Flag->value,
                'reason_code' => $reason->value,
                'state' => ModerationState::Flagged->value,
                'upheld_flag_item_id' => $flagItem->id,
            ],
            actorId: $actor->id,
        );
    }
}
