<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueStatusEvent;
use App\Modules\Moderation\Enums\ModerationSubject;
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
 *     and it is not approved. Then nothing was ever published and nobody has
 *     relied on it, so the report is withdrawn in the full sense: the issue,
 *     its status events and its queue item are deleted. This is the common
 *     case and the one docs/12 §15 describes as "deleted with the issue".
 *
 *   - **Someone has ruled on it, or it is published.** The reporter link is
 *     nulled and the row stays. An approved report stays exactly as it is,
 *     an anonymous community report, which is §15's own wording. One that is
 *     not approved is also moved to `archived`, because a moderator must not
 *     be asked to rule on a report whose reporter has left — and `archived`
 *     is how a report leaves the live queue without the decision trail being
 *     destroyed with it.
 *
 * Deleting the decisions instead and then the item would be the simpler code
 * and the wrong behaviour: `moderation_decisions` restricts deletion of its
 * item on purpose, because a decision is the record that a person with a name
 * made a judgement, and a citizen leaving does not unmake it.
 */
final class EraseAccountFromTenant
{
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

    /** Status events first: their foreign key to the issue restricts deletion. */
    private function withdraw(Issue $issue, ?ModerationItem $item): void
    {
        IssueStatusEvent::query()->where('issue_id', $issue->id)->delete();

        $item?->delete();

        $issue->delete();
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
