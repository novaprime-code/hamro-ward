<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Issues\Enums\LocationPrecision;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Enums\ReporterRelationship;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationItem;
use Illuminate\Support\Facades\DB;

/**
 * Erases one account from the municipality that is currently open
 * (docs/12 §15, HW-E30-F03-T03).
 *
 * The caller opens the tenant and records the result; this only knows how to
 * leave one database carrying no link to one citizen. It must be safe to run
 * twice, because the ledger that drives it stamps a row only after this
 * returns, and a crash in between is exactly what the ledger is for. Running
 * it a second time finds no reports to act on and is a no-op.
 *
 * WHAT HAPPENS TO A REPORT depends on whether anyone has ruled on it, which
 * is a different question from its state:
 *
 *   - **Nobody has ruled on it** — no moderation decision has been recorded,
 *     and it is not approved. Nothing was ever published and nobody has
 *     relied on it, so everything the citizen wrote is erased: the reporter
 *     link, the title, the description, the point on the map, the address
 *     they typed and the device fingerprint. The report is archived, and its
 *     queue item goes, because there is no longer anything to rule on.
 *
 *   - **Someone has ruled on it, or it is published.** The reporter link is
 *     nulled and the content stays: an approved report stays exactly as it
 *     is, an anonymous community report, which is docs/12 §15's own wording,
 *     and one a moderator has ruled on keeps the text their judgement was
 *     about. If it is not approved it is archived too, because a moderator
 *     must not be asked to rule on a report whose reporter has left.
 *
 * THE ROW ITSELF CANNOT GO, and docs/12 §15 asks for something the schema
 * forbids. §15 says a pending report is "deleted with the issue"; docs/05
 * §FR-ISS-08 makes `issue_status_events` append-only — a trigger refuses
 * UPDATE and DELETE, and the application role is not granted DELETE on it at
 * all — and that table's foreign key to `issues` restricts. Every report has
 * at least one timeline event from the moment it was filed, so no report can
 * ever be deleted by this application. Erasing the contents in place is the
 * same outcome for the citizen and does not need the timeline weakened for
 * everybody else (D-079). What is left is a husk: a ward, a category and a
 * date, which is not personal data and which keeps the tracking code they
 * were given resolving to something rather than to nothing.
 *
 * Deleting the decisions instead and then the item would be the simpler code
 * and the wrong behaviour: `moderation_decisions` restricts deletion of its
 * item on purpose, because a decision is the record that a person with a name
 * made a judgement, and a citizen leaving does not unmake it.
 */
final class EraseAccountFromTenant
{
    private const WITHDRAWN_TITLE = 'Withdrawn report';

    private const WITHDRAWN_DESCRIPTION = 'Withdrawn when the reporter deleted their account.';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    /**
     * @return array{withdrawn: int, unlinked: int}
     */
    public function handle(string $userId): array
    {
        return DB::connection('tenant')->transaction(function () use ($userId): array {
            $withdrawn = 0;
            $unlinked = 0;

            $issues = Issue::query()->where('reporter_user_id', $userId)->get();

            foreach ($issues as $issue) {
                $item = ModerationItem::query()
                    ->where('subject_type', ModerationSubject::Issue)
                    ->where('subject_id', $issue->id)
                    ->first();

                if ($this->nobodyHasRuledOn($issue, $item)) {
                    $this->withdraw($issue, $item);
                    $withdrawn++;

                    continue;
                }

                $this->unlink($issue, $item);
                $unlinked++;
            }

            // An appeal is the person's own argument to a moderator, about a
            // report that is no longer theirs.
            IssueAppeal::query()->whereIn('issue_id', $issues->pluck('id'))->delete();

            // What they said about a page stays; that they said it does not.
            Correction::query()->where('reporter_user_id', $userId)->update(['reporter_user_id' => null]);

            /*
             * Recorded even when both counts are zero. "This municipality held
             * nothing of theirs" is the answer a later question about whether
             * the deletion actually ran everywhere needs, and it is not the
             * same answer as silence.
             */
            $this->audit->tenant(
                ActorType::System,
                'account.erased',
                'user',
                $userId,
                ['after' => ['withdrawn' => $withdrawn, 'unlinked' => $unlinked]],
            );

            return ['withdrawn' => $withdrawn, 'unlinked' => $unlinked];
        });
    }

    private function nobodyHasRuledOn(Issue $issue, ?ModerationItem $item): bool
    {
        if ($issue->moderation_state === ModerationState::Approved) {
            return false;
        }

        return $item === null || ! $item->decisions()->exists();
    }

    /**
     * Everything the citizen wrote, gone, and the row left behind carrying
     * nothing of theirs.
     *
     * The placeholders are not display text and no screen reads them: the
     * report is archived, which is outside both the public query and the
     * queue. They exist because `title` and `description` are NOT NULL with
     * length checks of 5 and 10, so "empty" is not a value the table accepts.
     *
     * The fingerprint is replaced rather than blanked, and derived from the
     * issue id so that it stays unique: it is indexed with `submitted_at` for
     * the abuse limits, and one shared constant across every withdrawn report
     * would put them all in one bucket.
     */
    private function withdraw(Issue $issue, ?ModerationItem $item): void
    {
        $issue->forceFill([
            'reporter_user_id' => null,
            'reporter_relationship' => ReporterRelationship::Other,
            'reporter_link_purge_after' => null,
            'client_fingerprint' => hash('sha256', 'withdrawn:'.$issue->id),
            'title' => self::WITHDRAWN_TITLE,
            'description' => self::WITHDRAWN_DESCRIPTION,
            'location_text' => null,
            'location_public_precision' => LocationPrecision::WardOnly,
            'moderation_state' => ModerationState::Archived,
        ])->save();

        // Geography is never mapped on the model, so the point is dropped
        // with the explicit SQL every other writer of this column uses.
        DB::connection('tenant')
            ->table('issues')
            ->where('id', $issue->id)
            ->update(['location' => null]);

        $item?->delete();
    }

    private function unlink(Issue $issue, ?ModerationItem $item): void
    {
        $issue->forceFill([
            'reporter_user_id' => null,
            'reporter_link_purge_after' => null,
        ])->save();

        if ($issue->moderation_state === ModerationState::Approved) {
            return;
        }

        $issue->forceFill(['moderation_state' => ModerationState::Archived])->save();

        $item?->forceFill(['state' => ModerationState::Archived])->save();
    }
}
