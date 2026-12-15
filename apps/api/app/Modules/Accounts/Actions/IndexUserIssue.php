<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Issues\Models\Issue;
use Illuminate\Support\Facades\DB;

/**
 * Brings central's copy of one report into step with the municipality's own
 * row (HW-E30-F03-T01, docs/12 §4.3 and §14).
 *
 * Called by the outbox drain, inside the central transaction that also marks
 * the event processed, and by `hw:issues:reindex`. It reads the tenant row it
 * is given, so the caller must already be inside that municipality's tenancy.
 *
 * Idempotent by construction: one upsert on the (tenant_id, issue_id) key, so
 * applying the same event twice, or three events about one report out of
 * order, converges on whatever the tenant row says now rather than on
 * whichever event arrived last.
 */
final class IndexUserIssue
{
    /**
     * @return bool Whether central now holds a row for this report. False
     *              means the report has no reporter to list it for — which is
     *              a normal outcome, not a failure.
     */
    public function handle(string $tenantId, Issue $issue): bool
    {
        /*
         * No account to list it against: either the report was filed before
         * accounts existed, or the municipality has unlinked its reporter
         * (account deletion, or the retention purge of docs/12 §15). Both mean
         * central must hold nothing, and the second means it must stop holding
         * what it already has — so this is a delete, not a skip.
         */
        if ($issue->reporter_user_id === null) {
            $this->forget($tenantId, $issue->id);

            return false;
        }

        UserIssueIndexEntry::query()->upsert(
            [[
                'tenant_id' => $tenantId,
                'issue_id' => $issue->id,
                'user_id' => $issue->reporter_user_id,
                'public_id' => $issue->public_id,
                'ward_id' => $issue->ward_id,
                'title' => $issue->title,
                'language' => $issue->language->value,
                'moderation_state' => $issue->moderation_state->value,
                'lifecycle_status' => $issue->lifecycle_status->value,
                'submitted_at' => $issue->submitted_at,
                /*
                 * The tenant row's own timestamp. The list is ordered by it,
                 * so stamping now() would reshuffle every citizen's list each
                 * time the index was rebuilt. Falls back to submitted_at for a
                 * row old enough to predate timestamps on this table.
                 */
                'updated_at' => $issue->updated_at ?? $issue->submitted_at,
            ]],
            ['tenant_id', 'issue_id'],
            ['user_id', 'public_id', 'ward_id', 'title', 'language', 'moderation_state', 'lifecycle_status', 'submitted_at', 'updated_at'],
        );

        return true;
    }

    /** Drops central's row for a report, if it has one. */
    public function forget(string $tenantId, string $issueId): void
    {
        UserIssueIndexEntry::query()
            ->where('tenant_id', $tenantId)
            ->where('issue_id', $issueId)
            ->delete();
    }

    /**
     * Every report in the municipality the caller is currently inside, in
     * batches, for `hw:issues:reindex`.
     *
     * Reports with no reporter are passed through too: `handle` turns each
     * into a delete, which is how a rebuild clears rows central should no
     * longer be holding.
     *
     * @return int How many reports were read.
     */
    public function rebuildCurrentTenant(string $tenantId): int
    {
        $read = 0;

        // chunkById, not chunk: it pages by primary key, so a row the loop
        // updates cannot shift into or out of a later page.
        Issue::query()
            ->chunkById(500, function ($issues) use ($tenantId, &$read): void {
                DB::connection((string) config('tenancy.central_connection'))
                    ->transaction(function () use ($issues, $tenantId, &$read): void {
                        foreach ($issues as $issue) {
                            $this->handle($tenantId, $issue);
                            $read++;
                        }
                    });
            });

        return $read;
    }
}
