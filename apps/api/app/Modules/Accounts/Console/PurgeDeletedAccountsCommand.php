<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Enums\UserStatus;
use App\Modules\Accounts\Jobs\EraseDeletedAccounts;
use App\Modules\Accounts\Models\AccountDeletionTenant;
use App\Modules\Accounts\Models\User;
use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `hw:accounts:purge` — the last step of leaving (docs/12 §15,
 * HW-E30-F03-T03).
 *
 * Seven days after the request, the account row itself goes. The wait is not
 * a cooling-off period: it is the window the erasure needs to reach every
 * municipality, any of which can be unreachable on the day.
 *
 * SO THE CLOCK IS NOT THE ONLY CONDITION. An account is purged when its seven
 * days are up AND every municipality has reported back. An account whose
 * ledger still has an outstanding row is left alone and said so, loudly,
 * because the alternative is deleting the only record of whose reports still
 * carry a reporter id — which turns a slow deletion into a permanent leak.
 *
 * Idempotent and safe to run at any time. It is on the schedule daily, and
 * running it by hand after fixing whatever a municipality was refusing is the
 * intended way to finish a stuck deletion.
 */
final class PurgeDeletedAccountsCommand extends Command
{
    /**
     * docs/12 §15. Overridable for the same reason the drain is a job: so a
     * test can describe the eighth day without waiting a week for it.
     */
    private const DAYS = 7;

    protected $signature = 'hw:accounts:purge {--days= : Override the seven-day wait, for tests and for finishing a stuck deletion}';

    protected $description = 'Delete accounts whose deletion has been carried out everywhere and whose seven days are up';

    public function handle(RecordAuditEvent $audit): int
    {
        $days = $this->option('days');
        $wait = is_numeric($days) ? max(0, (int) $days) : self::DAYS;

        $due = User::query()
            ->where('status', UserStatus::DeletedPending)
            ->whereNotNull('deletion_requested_at')
            ->where('deletion_requested_at', '<=', now()->subDays($wait))
            ->orderBy('deletion_requested_at')
            ->get();

        if ($due->isEmpty()) {
            $this->info('No account is due.');

            return self::SUCCESS;
        }

        $purged = 0;
        $waiting = 0;

        foreach ($due as $user) {
            $outstanding = AccountDeletionTenant::query()
                ->where('user_id', $user->id)
                ->whereNull('completed_at')
                ->count();

            if ($outstanding > 0) {
                $waiting++;

                $this->warn(sprintf(
                    'Account %s is due but %d municipalit%s have not finished; not purging.',
                    $user->id,
                    $outstanding,
                    $outstanding === 1 ? 'y' : 'ies',
                ));

                continue;
            }

            $this->purge($user, $audit);
            $purged++;
        }

        $this->info(sprintf('Purged %d account(s); %d still waiting on a municipality.', $purged, $waiting));

        // Whatever is still waiting gets another go now rather than in a
        // minute: this command is also what an operator runs by hand after
        // fixing the municipality that was refusing.
        if ($waiting > 0) {
            EraseDeletedAccounts::dispatch();
        }

        return self::SUCCESS;
    }

    /**
     * The audit event is written BEFORE the row, in the same transaction, and
     * records the id and nothing else. That the account existed and was
     * deleted on request is the one fact the trail has to keep; the email and
     * the name are the facts it must not.
     */
    private function purge(User $user, RecordAuditEvent $audit): void
    {
        DB::connection((string) config('tenancy.central_connection'))->transaction(function () use ($user, $audit): void {
            $audit->central(
                ActorType::System,
                'account.purged',
                'user',
                $user->id,
                ['before' => ['status' => UserStatus::DeletedPending->value]],
            );

            // The ledger has done its work. Keeping finished rows would leave
            // a list of which municipalities a departed citizen had reported
            // in, which is the shape of the thing they asked to be rid of.
            AccountDeletionTenant::query()->where('user_id', $user->id)->delete();

            $user->delete();
        });

        $this->line("Purged {$user->id}.");
    }
}
