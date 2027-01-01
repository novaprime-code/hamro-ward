<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Exceptions\AppealRefused;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Moderation\Support\SubjectState;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use Illuminate\Support\Facades\DB;

/**
 * "You refused my report, and I think that was a mistake"
 * (HW-E15-F02-T03, FR-ISS-15).
 *
 * The appeal reopens the report's OWN moderation item (`D-126`), so whoever
 * takes it reads the refusal and the appeal together. Who may settle it is
 * ModerationAuthority's business (`D-127`).
 *
 * Once per report (`D-128`): an appeal against the answer to an appeal is a
 * loop, and the same text can always be sent as a new report.
 *
 * The caller has already checked that the report is this person's.
 */
final class AppealRefusal
{
    public const AUDIT_APPEALED = 'issue.appealed';

    public function __construct(
        private readonly SubjectState $subjectState,
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    /** @throws AppealRefused */
    public function handle(Issue $issue, string $message): IssueAppeal
    {
        return DB::connection((string) config('tenancy.tenant_connection'))
            ->transaction(fn (): IssueAppeal => $this->write($issue->id, $message));
    }

    private function write(string $issueId, string $message): IssueAppeal
    {
        // Two taps on one button queue here, and the second finds the first.
        $issue = Issue::query()->whereKey($issueId)->lockForUpdate()->firstOrFail();

        if (IssueAppeal::query()->where('issue_id', $issue->id)->exists()) {
            throw AppealRefused::alreadyMade();
        }

        $item = ModerationItem::query()
            ->where('subject_type', ModerationSubject::Issue)
            ->where('subject_id', $issue->id)
            ->first();

        if ($issue->moderation_state !== ModerationState::Rejected || $item === null) {
            throw AppealRefused::notRefused();
        }

        $appeal = IssueAppeal::query()->create([
            'issue_id' => $issue->id,
            'moderation_item_id' => $item->id,
            'message' => $message,
            'refused_by' => $this->whoRefused($item),
        ]);

        // A fresh target, and nobody's: it was probably still assigned to the
        // person who refused it.
        $item->state = ModerationState::NeedsReview;
        $item->assigned_to = null;
        $item->due_at = now()->addHours((int) config('moderation.turnaround_hours.issues', 24));
        $item->save();

        $this->subjectState->apply($item, ModerationState::NeedsReview);

        // So the reporter's own list says "waiting" again.
        $this->outbox->handle(RecordModerationDecision::DECIDED, 'issue', $issue->id, [
            'moderation_item_id' => $item->id,
            'state' => ModerationState::NeedsReview->value,
            'ward_id' => $item->ward_id,
        ]);

        // Neither the words nor who sent them (NFR-PRV-03).
        $this->audit->tenant(
            actor: ActorType::Public,
            action: self::AUDIT_APPEALED,
            subjectType: 'issue',
            subjectId: $issue->id,
            changes: ['after' => ['public_id' => $issue->public_id, 'moderation_item_id' => $item->id]],
        );

        return $appeal;
    }

    /**
     * Everybody whose judgement the refusal was: whoever rejected it, and
     * under the two-person rule whoever proposed that and whoever confirmed.
     *
     * @return list<string>
     */
    private function whoRefused(ModerationItem $item): array
    {
        return array_values(ModerationDecision::query()
            ->where('moderation_item_id', $item->id)
            ->where(fn ($query) => $query
                ->whereIn('decision', [ModerationDecisionType::Reject->value, ModerationDecisionType::Confirm->value])
                ->orWhere('proposes', ModerationDecisionType::Reject->value))
            ->pluck('actor_staff_id')
            ->unique()
            ->all());
    }
}
