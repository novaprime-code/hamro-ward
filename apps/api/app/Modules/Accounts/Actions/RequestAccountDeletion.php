<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Enums\UserStatus;
use App\Modules\Accounts\Jobs\EraseDeletedAccounts;
use App\Modules\Accounts\Models\AccountDeletionTenant;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * A citizen asks to leave (docs/12 §15, HW-E30-F03-T03).
 *
 * Everything that can be done in central is done here, in one transaction,
 * before the response: the account stops working, its sessions stop working,
 * and its saved wards are gone. What cannot be done here — reports held in
 * other databases — becomes a row per municipality for the drain to work
 * through, so the request survives this process dying one line later.
 *
 * The account is NOT deleted now. docs/12 §15 gives it seven days, and the
 * reason is not a cooling-off period for the citizen: it is that the erasure
 * has to reach several databases that can each be down at this moment, and a
 * row deleted now would take with it the only record of whose reports still
 * need detaching.
 *
 * EVERY municipality gets a row, not only the ones central's index says hold
 * a report. The index is a cache filled by the outbox, so a report filed a
 * second ago is not in it yet, and "all tenants" (§15) is a guarantee rather
 * than a best effort. A municipality that holds nothing of theirs costs one
 * query to find that out.
 */
final class RequestAccountDeletion
{
    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function handle(User $user, ?string $requestId = null): User
    {
        $central = DB::connection((string) config('tenancy.central_connection'));

        $central->transaction(function () use ($user, $requestId): void {
            $user->forceFill([
                'status' => UserStatus::DeletedPending,
                'deletion_requested_at' => now(),

                // Not a credential any more, and a remembered browser would
                // otherwise sign straight back in to a dead account.
                'remember_token' => null,
            ])->save();

            /*
             * Saved wards go now, not with the row in seven days: §15 keeps
             * them only "until the user removes them or deletes the account",
             * and they are the most personal thing the account holds.
             */
            $user->wards()->delete();

            /*
             * Central's copy of their reports. The reports themselves are
             * dealt with municipality by municipality; this is only the
             * citizen's own view of them, and the account it belonged to can
             * no longer be signed in to.
             */
            UserIssueIndexEntry::query()->where('user_id', $user->id)->delete();

            $this->revokeSessions($user);
            $this->forgetPasswordResets($user);
            $this->fanOutToEveryMunicipality($user);

            $this->audit->central(
                ActorType::Public,
                'account.deletion_requested',
                'user',
                $user->id,
                ['after' => ['status' => UserStatus::DeletedPending->value]],
                $requestId,
                $user->id,
            );
        });

        // After the commit: the drain reads rows this transaction wrote, and
        // a queue fast enough to start before it commits would find none.
        EraseDeletedAccounts::dispatch();

        return $user;
    }

    /**
     * Cookie sessions are rows (docs/12 §11.2), so revoking them is deleting
     * them. Staff sit in the same table on a different guard; the id is a
     * uuid, so there is nothing of theirs to catch by accident.
     */
    private function revokeSessions(User $user): void
    {
        DB::connection((string) config('tenancy.central_connection'))
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * A reset token is keyed by email, not by user id, so the hard delete in
     * seven days would not take it: the account row would be gone and its
     * address would still be sitting in the database. It is also the one row
     * that could put a password back on an account that is on its way out.
     */
    private function forgetPasswordResets(User $user): void
    {
        DB::connection((string) config('tenancy.central_connection'))
            ->table('password_reset_tokens')
            ->where('email', $user->email)
            ->delete();
    }

    private function fanOutToEveryMunicipality(User $user): void
    {
        $rows = Tenant::query()
            ->pluck('id')
            ->map(fn (string $tenantId): array => [
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'completed_at' => null,
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->all();

        if ($rows === []) {
            return;
        }

        /*
         * Upsert, not insert: asking twice is a thing a worried person does,
         * and the second ask must not collide with the first or reopen a
         * municipality already finished.
         */
        AccountDeletionTenant::query()->upsert($rows, ['user_id', 'tenant_id'], ['updated_at']);
    }
}
