<?php

declare(strict_types=1);

namespace App\Modules\Issues\Actions;

use App\Modules\Issues\Exceptions\ReaderActionRefused;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueConfirmation;
use App\Modules\Issues\Support\ReaderActionLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "I see this too" (`HW-E11-F04`, FR-ISS-14).
 *
 * The count is the whole effect. It does NOT move the report to
 * `community_confirmed`: that is a step on the public timeline, taken by a
 * member of staff who can be asked why, and a number that needs no account to
 * raise must not be able to take it for them.
 *
 * Every answer is the same shape — the count as it now stands — whether or
 * not this tap changed it. In particular a tap from the reporter's own client
 * is not counted and is NOT told so: the others who share that address are
 * the reporter's household and office, and "this report came from your
 * connection" would name them.
 *
 * Runs inside the municipality, which the caller has opened.
 */
final class ConfirmIssue
{
    public function __construct(private readonly ReaderActionLimits $limits) {}

    /**
     * @return int how many clients have confirmed the report
     *
     * @throws ReaderActionRefused
     */
    public function handle(Issue $issue, ?string $userId, string $fingerprint, string $addressHash): int
    {
        $row = Issue::query()->whereKey($issue->id)->firstOrFail();

        $theirOwn = $row->client_fingerprint === $fingerprint
            || ($userId !== null && $row->reporter_user_id === $userId);

        if ($theirOwn || $this->alreadyConfirmed($row, $fingerprint)) {
            return $row->confirmations_count;
        }

        $this->limits->assertWithinLimits(ReaderActionLimits::CONFIRMATIONS, $fingerprint, $addressHash, $row->id);

        $counted = DB::connection((string) config('tenancy.tenant_connection'))->transaction(
            function () use ($row, $fingerprint): bool {
                // The unique index decides, so two taps at once count once.
                $inserted = IssueConfirmation::query()->insertOrIgnore([
                    'id' => (string) Str::uuid7(),
                    'issue_id' => $row->id,
                    'client_fingerprint' => $fingerprint,
                    'created_at' => now(),
                ]);

                if ($inserted === 0) {
                    return false;
                }

                // Without touching updated_at: it orders the reporter's own
                // list, and a neighbour agreeing is not news about a report.
                Issue::query()->toBase()->where('id', $row->id)->increment('confirmations_count');

                return true;
            },
        );

        if ($counted) {
            $this->limits->record(ReaderActionLimits::CONFIRMATIONS, $fingerprint, $addressHash, $row->id);
        }

        return (int) Issue::query()->whereKey($row->id)->value('confirmations_count');
    }

    private function alreadyConfirmed(Issue $issue, string $fingerprint): bool
    {
        return IssueConfirmation::query()
            ->where('issue_id', $issue->id)
            ->where('client_fingerprint', $fingerprint)
            ->exists();
    }
}
