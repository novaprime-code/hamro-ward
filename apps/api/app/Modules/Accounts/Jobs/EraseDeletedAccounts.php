<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Modules\Accounts\Actions\EraseAccountFromTenant;
use App\Modules\Accounts\Models\AccountDeletionTenant;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Works through the deletion ledger (docs/12 §15, HW-E30-F03-T03).
 *
 * The mirror of DispatchTenantOutbox, running the other way: that drains one
 * municipality's events into central, this carries central's one instruction
 * into each municipality. The ledger row is stamped only after that
 * municipality's transaction has committed, so a crash in between leaves the
 * row outstanding and the next run does it again — which is safe, because
 * EraseAccountFromTenant finds nothing the second time.
 *
 * ONE MUNICIPALITY BEING UNREACHABLE MUST NOT BLOCK THE OTHERS. A database
 * that is down, mid-migration or newly onboarded is an ordinary condition,
 * and the citizen's reports in the other four should not wait for it. So a
 * failure is recorded against its own row and the loop goes on; the row stays
 * outstanding, the next run retries it, and the hard delete will not happen
 * until it succeeds.
 *
 * Unique, so the minute-by-minute schedule cannot start a second drain over
 * rows the first is still working through.
 */
final class EraseDeletedAccounts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Small on purpose. Each row opens a database and runs a transaction in
     * it, and the schedule comes round every minute, so there is no reason to
     * hold many connections open in one pass.
     */
    private const BATCH = 50;

    public function uniqueId(): string
    {
        return 'account-deletions';
    }

    public function handle(TenantManager $tenancy, EraseAccountFromTenant $erase): void
    {
        $rows = AccountDeletionTenant::query()->outstanding()->limit(self::BATCH)->get();

        foreach ($rows as $row) {
            $tenant = Tenant::query()->find($row->tenant_id);

            /*
             * The municipality has left the platform since the request, and
             * took its own copy of the data with it. There is nothing to
             * erase, so the row is finished rather than left to block the
             * hard delete for ever.
             */
            if (! $tenant instanceof Tenant) {
                $row->forceFill(['completed_at' => now(), 'last_error' => null])->save();

                continue;
            }

            try {
                $counts = $tenancy->run(
                    $tenant,
                    fn (): array => $erase->handle($row->user_id),
                    allowInactive: true,
                );

                $row->forceFill([
                    'completed_at' => now(),
                    'attempts' => $row->attempts + 1,
                    'last_error' => null,
                ])->save();

                Log::info('Account erased from a municipality', [
                    'tenant_id' => $tenant->id,
                    'withdrawn' => $counts['withdrawn'],
                    'unlinked' => $counts['unlinked'],
                ]);
            } catch (Throwable $e) {
                /*
                 * The message, not the trace, and no user id: this row is read
                 * by whoever asks why a deletion has not finished, and it
                 * should tell them which municipality is refusing without
                 * becoming somewhere a reporter's identity is written down
                 * again.
                 */
                $row->forceFill([
                    'attempts' => $row->attempts + 1,
                    'last_error' => mb_substr($e->getMessage(), 0, 500),
                ])->save();

                Log::warning('A municipality refused an account erasure', [
                    'tenant_id' => $tenant->id,
                    'attempts' => $row->attempts,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
