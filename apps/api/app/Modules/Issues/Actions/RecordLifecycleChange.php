<?php

declare(strict_types=1);

namespace App\Modules\Issues\Actions;

use App\Modules\Accounts\Actions\PurgeReporterLinks;
use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Exceptions\LifecycleRefused;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Staff\Models\StaffUser;
use App\Modules\Tenancy\Actions\RecordOutboxEvent;
use Illuminate\Support\Facades\DB;

/**
 * Moves a report along its public timeline (`HW-E14-F01-T03`, FR-ISS-08).
 *
 * This is a different question from moderation, and the two are deliberately
 * separate columns and separate actions: `moderation_state` is whether the
 * public may see the report, `lifecycle_status` is what has happened to the
 * problem. A report can be approved and still open; it cannot be resolved and
 * unapproved, which is the one rule below.
 *
 * NOT A FREE TRANSITION GRAPH. The statuses have an order — reported, then
 * acknowledged, then in progress, then resolved — but a municipality does not
 * move through it tidily, and a graph that insisted on the tidy path would be
 * worked around by a moderator picking whatever it would accept. So any
 * status may follow any other, and the TIMELINE records every move, including
 * the ones that go backwards. A problem that was called resolved and came
 * back is the most important thing this timeline can show (docs/03 §2: the
 * product is about what actually happened), and a schema that could not
 * express it would be lying on the municipality's behalf.
 *
 * The note is bilingual and optional. It is shown to the public beside the
 * step, so it is the one place a municipality can say "the contractor starts
 * on Sunday" — and the one place a careless moderator could publish somebody's
 * name, which is why it is capped and audited like everything else.
 */
final class RecordLifecycleChange
{
    /** Written to the tenant outbox when a report's timeline moves. */
    public const CHANGED = 'issue.lifecycle.changed';

    /** The audit action for a timeline step. */
    public const AUDIT_CHANGED = 'issue.lifecycle.changed';

    public function __construct(
        private readonly RecordOutboxEvent $outbox,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @throws LifecycleRefused
     */
    public function handle(
        Issue $issue,
        StaffUser $actor,
        LifecycleStatus $to,
        ?string $noteNe = null,
        ?string $noteEn = null,
    ): IssueStatusEvent {
        $from = $issue->lifecycle_status;

        if ($from === $to) {
            throw LifecycleRefused::alreadyThere($to);
        }

        /*
         * A report the public cannot see has no public timeline to move. The
         * refusal matters most for `rejected`: a rejected report that somebody
         * then marks `resolved` would be a municipality claiming credit for
         * fixing something it had refused to publish.
         */
        if ($issue->moderation_state !== ModerationState::Approved) {
            throw LifecycleRefused::notApproved($issue->moderation_state);
        }

        return DB::connection((string) config('tenancy.tenant_connection'))->transaction(
            fn (): IssueStatusEvent => $this->write($issue, $actor, $from, $to, $noteNe, $noteEn),
        );
    }

    private function write(
        Issue $issue,
        StaffUser $actor,
        LifecycleStatus $from,
        LifecycleStatus $to,
        ?string $noteNe,
        ?string $noteEn,
    ): IssueStatusEvent {
        $issue->lifecycle_status = $to;

        /*
         * Resolving a report starts the clock on its reporter link (docs/12
         * §15: "the link is removed 90 days after resolution or on account
         * deletion"). The date is stored rather than derived, because what it
         * is 90 days from is the moment the problem was CALLED resolved, and
         * a report that is resolved, reopened and resolved again has more
         * than one of those — the latest is the one that counts, so each
         * resolution moves the date forward and each reopening clears it.
         * `hw:accounts:purge` is what reads it.
         */
        $issue->reporter_link_purge_after = $to === LifecycleStatus::Resolved
            ? now()->addDays(PurgeReporterLinks::DAYS)
            : null;

        $issue->save();

        $event = IssueStatusEvent::query()->create([
            'issue_id' => $issue->id,
            'from_status' => $from,
            'to_status' => $to,
            'note_ne' => $this->trimmed($noteNe),
            'note_en' => $this->trimmed($noteEn),
            'actor_staff_id' => $actor->id,
        ]);

        $this->outbox->handle(self::CHANGED, 'issue', $issue->id, [
            'public_id' => $issue->public_id,
            'ward_id' => $issue->ward_id,
            'from' => $from->value,
            'to' => $to->value,
        ]);

        /*
         * The trail records the move and whether a note was published with
         * it, not the note itself: the note is public and lives on the
         * timeline, and copying public text into an append-only table only
         * makes it outlive the report it belongs to (NFR-PRV-03).
         */
        $this->audit->tenant(
            actor: ActorType::Staff,
            action: self::AUDIT_CHANGED,
            subjectType: 'issue',
            subjectId: $issue->id,
            changes: [
                'before' => ['lifecycle_status' => $from->value],
                'after' => ['lifecycle_status' => $to->value],
                'has_note' => $this->trimmed($noteNe) !== null || $this->trimmed($noteEn) !== null,
            ],
            actorId: $actor->id,
        );

        return $event;
    }

    private function trimmed(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $note = trim($note);

        return $note === '' ? null : $note;
    }
}
