<?php

declare(strict_types=1);

namespace App\Modules\Issues\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\FlagReason;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Exceptions\ReaderActionRefused;
use App\Modules\Issues\Models\ContentFlag;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\ReaderActionLimits;
use App\Modules\Moderation\Actions\EnqueueModerationItem;
use App\Modules\Moderation\Enums\ModerationSubject;
use Illuminate\Support\Facades\DB;

/**
 * A reader says a published report should not be public (`HW-E11-F03-T02`,
 * FR-ISS-13).
 *
 * THE REPORT STAYS UP. A flag is a question for a moderator and nothing more:
 * if it hid the report, anybody who disliked one could take it down for a day
 * by tapping a button, and the reports most worth reading are the ones
 * somebody would like gone.
 *
 * Many flags on one report are ONE piece of work. The first opens an item in
 * the flags queue; the rest join it while it is open, so a campaign against a
 * report cannot bury the queue, and a moderator rules once with every reason
 * in front of them. A flag that arrives after the ruling opens a new item.
 *
 * Runs inside the municipality, which the caller has opened.
 */
final class FlagIssue
{
    public const AUDIT_FLAGGED = 'issue.flagged';

    public function __construct(
        private readonly ReaderActionLimits $limits,
        private readonly EnqueueModerationItem $enqueue,
        private readonly RecordAuditEvent $audit,
    ) {}

    /** @throws ReaderActionRefused */
    public function handle(
        Issue $issue,
        FlagReason $reason,
        ?string $details,
        string $fingerprint,
        string $addressHash,
    ): void {
        // Asked before the limits: a second tap costs nothing and says
        // nothing new, so it is answered like the first rather than refused.
        if ($this->alreadyFlagged($issue, $fingerprint)) {
            return;
        }

        $this->limits->assertWithinLimits(ReaderActionLimits::FLAGS, $fingerprint, $addressHash, $issue->id);

        $written = DB::connection((string) config('tenancy.tenant_connection'))
            ->transaction(fn (): bool => $this->write($issue, $reason, $details, $fingerprint));

        if ($written) {
            $this->limits->record(ReaderActionLimits::FLAGS, $fingerprint, $addressHash, $issue->id);
        }
    }

    private function write(Issue $issue, FlagReason $reason, ?string $details, string $fingerprint): bool
    {
        // One flag at a time per report: two first flags arriving together
        // must open one item between them, not one each.
        Issue::query()->whereKey($issue->id)->lockForUpdate()->firstOrFail(['id']);

        if ($this->alreadyFlagged($issue, $fingerprint)) {
            return false;
        }

        $openItemId = ContentFlag::query()
            ->where('subject_type', ContentFlag::SUBJECT_ISSUE)
            ->where('subject_id', $issue->id)
            ->whereIn('state', [ModerationState::Pending, ModerationState::NeedsReview, ModerationState::Flagged])
            ->value('moderation_item_id');

        $flag = ContentFlag::query()->create([
            'subject_type' => ContentFlag::SUBJECT_ISSUE,
            'subject_id' => $issue->id,
            'moderation_item_id' => $openItemId,
            'reason' => $reason,
            'details' => $details,
            'client_fingerprint' => $fingerprint,
            'state' => ModerationState::Pending,
        ]);

        if ($openItemId === null) {
            $item = $this->enqueue->handle(
                subject: ModerationSubject::ContentFlag,
                subjectId: $flag->id,
                wardId: $issue->ward_id,
            );

            $flag->update(['moderation_item_id' => $item->id]);
        }

        // The reason, and not the words: `details` lives in content_flags,
        // and this table is append-only (NFR-PRV-03).
        $this->audit->tenant(
            actor: ActorType::Public,
            action: self::AUDIT_FLAGGED,
            subjectType: 'issue',
            subjectId: $issue->id,
            changes: ['after' => ['public_id' => $issue->public_id, 'reason' => $reason->value]],
        );

        return true;
    }

    private function alreadyFlagged(Issue $issue, string $fingerprint): bool
    {
        return ContentFlag::query()
            ->where('subject_type', ContentFlag::SUBJECT_ISSUE)
            ->where('subject_id', $issue->id)
            ->where('client_fingerprint', $fingerprint)
            ->exists();
    }
}
