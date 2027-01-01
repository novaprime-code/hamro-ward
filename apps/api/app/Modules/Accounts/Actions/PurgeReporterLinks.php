<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Models\IssueAppeal;
use Illuminate\Support\Facades\DB;

/**
 * Forgets who reported a problem that was fixed 90 days ago (docs/12 §15:
 * "the link is removed 90 days after resolution or on account deletion").
 *
 * The other half of the same sentence as account deletion, and built in the
 * same change for that reason: `issues.reporter_link_purge_after` has existed
 * since the table was created and until now nothing wrote it and nothing read
 * it, so the retention rule was documented and not enforced.
 *
 * WHY 90 DAYS AT ALL. A resolved report still needs its reporter for a while:
 * they are the person who can say it was not actually fixed, and reopening is
 * a normal thing for a drain in a monsoon. After three months that is no
 * longer true, and what is left is a link between a named citizen and a
 * complaint about their ward — which is the kind of record that is only ever
 * a liability to the person in it.
 *
 * Runs inside the municipality, which the caller has opened; the report
 * itself is untouched, as it is for a deleted account.
 */
final class PurgeReporterLinks
{
    /** §15's ninety days, named once so the writer and the reader agree. */
    public const DAYS = 90;

    public const PURGED = 'issue.reporter_link_purged';

    public function __construct(private readonly RecordAuditEvent $audit) {}

    /**
     * @return int How many links this municipality let go of.
     */
    public function handle(): int
    {
        $purged = 0;

        DB::connection((string) config('tenancy.tenant_connection'))->transaction(
            function () use (&$purged): void {
                Issue::query()
                    ->whereNotNull('reporter_user_id')
                    ->whereNotNull('reporter_link_purge_after')
                    ->whereDate('reporter_link_purge_after', '<=', now()->toDateString())
                    ->orderBy('id')
                    ->chunkById(200, function ($issues) use (&$purged): void {
                        foreach ($issues as $issue) {
                            /*
                             * `reporter_relationship` stays, for the reason it
                             * stays on a deleted account's reports: with no
                             * account behind it, it describes nobody.
                             */
                            $issue->forceFill([
                                'reporter_user_id' => null,
                                'reporter_link_purge_after' => null,
                            ])->save();

                            // Words written as the reporter go with the link.
                            IssueAppeal::query()->where('issue_id', $issue->id)->delete();

                            $purged++;
                        }
                    });
            },
        );

        if ($purged > 0) {
            /*
             * No subject. This is a run-level event — one sweep that let go
             * of however many links — and the table pairs subject_type with
             * subject_id, so naming a type without an id is refused. Naming
             * each report instead would put a list of exactly which reports
             * had a reporter into an append-only table, which is the opposite
             * of what the sweep is for.
             */
            $this->audit->tenant(
                actor: ActorType::System,
                action: self::PURGED,
                changes: ['after' => ['purged' => $purged, 'after_days' => self::DAYS]],
            );
        }

        return $purged;
    }
}
